'use strict';
// Builds public/assets/import-template.xlsx and import-sample.xlsx from the CSV versions. Run: node scripts/make-import-files.js
const fs = require('fs');
const path = require('path');
const ExcelJS = require('exceljs');
const { parseCsv } = require('../src/lib/importer');

const dir = path.join(__dirname, '..', 'public', 'assets');
const WIDTHS = [32, 48, 20, 14, 14];

async function build(name) {
  const grid = parseCsv(fs.readFileSync(path.join(dir, `${name}.csv`), 'utf8').replace(/^﻿/, ''), ',');
  const wb = new ExcelJS.Workbook();
  const ws = wb.addWorksheet('Tasks');
  grid.forEach((cells, i) => {
    const row = ws.addRow(cells); // dates stay text, so no regional date surprises
    if (i === 0) { row.font = { bold: true }; row.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: 'FFE8EEFF' } }; }
  });
  WIDTHS.forEach((w, i) => { ws.getColumn(i + 1).width = w; });
  ws.getColumn(4).numFmt = '@';
  ws.views = [{ state: 'frozen', ySplit: 1 }];
  await wb.xlsx.writeFile(path.join(dir, `${name}.xlsx`));
}

Promise.all(['import-template', 'import-sample'].map(build)).then(() => console.log('written'));
