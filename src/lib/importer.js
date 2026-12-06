'use strict';
// Reads a task list from a file's text (CSV exported from Excel/Sheets/Jira/Azure, or JSON) into plain rows.
// Pure functions, no database.
const { parseDate } = require('./util');

const MAX_ROWS = 500;

/** RFC 4180 style CSV parser (quotes, doubled quotes, newlines inside quotes). Delimiter is passed in. */
function parseCsv(text, delim) {
  const rows = []; let row = []; let cur = ''; let inQ = false;
  for (let i = 0; i < text.length; i++) {
    const ch = text[i];
    if (inQ) {
      if (ch === '"') { if (text[i + 1] === '"') { cur += '"'; i++; } else inQ = false; } else cur += ch;
    } else if (ch === '"') inQ = true;
    else if (ch === delim) { row.push(cur); cur = ''; }
    else if (ch === '\n' || ch === '\r') {
      if (ch === '\r' && text[i + 1] === '\n') i++;
      row.push(cur); cur = ''; rows.push(row); row = [];
    } else cur += ch;
  }
  if (cur !== '' || row.length) { row.push(cur); rows.push(row); }
  return rows.filter((r) => r.some((c) => c.trim() !== ''));
}

/** Pick the delimiter (comma, semicolon or tab) that appears most in the first line. */
function detectDelimiter(text) {
  const first = text.split(/\r?\n/, 1)[0] || '';
  return [',', ';', '\t'].map((d) => [d, first.split(d).length]).sort((a, b) => b[1] - a[1])[0][0];
}

const HEADERS = {
  title: ['title', 'summary', 'name', 'task', 'tasktitle', 'taskname', 'workitemtitle', 'subject'],
  description: ['description', 'details', 'notes', 'note', 'body', 'comment'],
  status: ['status', 'state', 'column', 'stage', 'workitemstate'],
  due_date: ['duedate', 'due', 'deadline', 'targetdate', 'enddate', 'finishdate'],
  assignee: ['assignee', 'assignedto', 'assign', 'owner'],
};
const normalize = (h) => String(h).toLowerCase().replace(/[^a-z0-9]/g, '');

function mapRecord(rec) {
  const out = {};
  for (const [k, v] of Object.entries(rec)) {
    const n = normalize(k);
    for (const [field, names] of Object.entries(HEADERS)) {
      if (names.includes(n) && out[field] === undefined) out[field] = v === null || v === undefined ? '' : String(v);
    }
  }
  return out;
}

/** Text of a file -> array of {title, description, status, due_date, assignee} (strings, not yet validated). */
function readRows(content) {
  let text = String(content || '').replace(/^﻿/, '');
  if (text.trim() === '') return { error: 'The file is empty.' };
  const t = text.trim();
  let records;
  if (t.startsWith('[') || t.startsWith('{')) {
    let data;
    try { data = JSON.parse(t); } catch (e) { return { error: "We couldn't read that file as JSON." }; }
    if (!Array.isArray(data)) data = Array.isArray(data.tasks) ? data.tasks : (Array.isArray(data.items) ? data.items : null);
    if (!data) return { error: 'The JSON file should be a list of tasks.' };
    records = data.filter((d) => d && typeof d === 'object' && !Array.isArray(d));
  } else {
    const grid = parseCsv(text, detectDelimiter(text));
    if (grid.length < 2) return { error: 'The file needs a header row (Title, Description, Status, Due date) and at least one task.' };
    const head = grid[0];
    records = grid.slice(1).map((cells) => { const r = {}; head.forEach((h, i) => { r[h] = cells[i] === undefined ? '' : cells[i]; }); return r; });
  }
  return finish(records);
}

function finish(records) {
  const rows = records.map(mapRecord);
  if (!rows.some((r) => r.title !== undefined)) return { error: 'We could not find a "Title" column. Use the template for the right column names.' };
  if (rows.length > MAX_ROWS) return { error: `Please import at most ${MAX_ROWS} tasks at a time.` };
  return { rows };
}

const STATUS_WORDS = {
  todo: 'todo', to_do: 'todo', open: 'todo', new: 'todo', backlog: 'todo', planned: 'todo', pending: 'todo', notstarted: 'todo', proposed: 'todo',
  inprogress: 'in_progress', in_progress: 'in_progress', doing: 'in_progress', active: 'in_progress', started: 'in_progress', wip: 'in_progress', inreview: 'in_progress', review: 'in_progress', testing: 'in_progress',
  waitingonclient: 'waiting_on_client', waiting_on_client: 'waiting_on_client', waiting: 'waiting_on_client', blocked: 'waiting_on_client', onhold: 'waiting_on_client', hold: 'waiting_on_client', clientaction: 'waiting_on_client',
  done: 'done', closed: 'done', complete: 'done', completed: 'done', resolved: 'done', finished: 'done',
};

/** 'In Progress' / 'Closed' / 'to do' ... -> one of the four statuses; null if unknown; 'todo' if blank. */
function mapStatus(s) {
  const k = String(s || '').toLowerCase().replace(/[^a-z_]/g, '');
  if (k === '') return 'todo';
  return STATUS_WORDS[k] || null;
}

/** '2026-12-31', '2026-12-31 00:00:00', '31/12/2026', '31-12-2026' (day first) -> 'YYYY-MM-DD'; '' -> null; bad -> undefined. */
function mapDate(s) {
  const v = String(s || '').trim();
  if (v === '') return null;
  const iso = /^(\d{4}-\d{2}-\d{2})(?:[ T].*)?$/.exec(v);
  if (iso) return parseDate(iso[1]) || undefined;
  const dmy = /^(\d{1,2})[/.-](\d{1,2})[/.-](\d{4})$/.exec(v);
  if (dmy) return parseDate(`${dmy[3]}-${dmy[2].padStart(2, '0')}-${dmy[1].padStart(2, '0')}`) || undefined;
  return undefined;
}

const cellText = (v) => {
  if (v === null || v === undefined) return '';
  if (v instanceof Date) return Number.isNaN(v.getTime()) ? '' : v.toISOString().slice(0, 10); // Excel dates arrive as UTC midnight
  if (typeof v === 'object') {
    if (v.result !== undefined) return cellText(v.result); // formula
    if (Array.isArray(v.richText)) return v.richText.map((t) => t.text).join('');
    if (v.text !== undefined) return cellText(v.text); // hyperlink
    return '';
  }
  return String(v);
};

/** An Excel (.xlsx) file as a Buffer -> same result as readRows. The first sheet is read; its first row is the header. */
async function readXlsx(buffer) {
  const ExcelJS = require('exceljs');
  const wb = new ExcelJS.Workbook();
  try { await wb.xlsx.load(buffer); } catch (e) { return { error: "We couldn't read that Excel file. Please save it as .xlsx and try again." }; }
  const ws = wb.worksheets[0];
  if (!ws || ws.actualRowCount < 2) return { error: 'The file needs a header row (Title, Description, Status, Due date) and at least one task.' };
  const head = []; ws.getRow(1).eachCell({ includeEmpty: true }, (c, n) => { head[n] = cellText(c.value).trim(); });
  const records = [];
  for (let r = 2; r <= ws.rowCount && records.length <= MAX_ROWS; r++) {
    const rec = {}; let any = false;
    head.forEach((h, n) => { if (!h) return; const v = cellText(ws.getRow(r).getCell(n).value); rec[h] = v; if (v.trim() !== '') any = true; });
    if (any) records.push(rec);
  }
  return finish(records);
}

module.exports = { readRows, readXlsx, mapStatus, mapDate, parseCsv, MAX_ROWS };
