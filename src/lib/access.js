'use strict';
const db = require('./db');

/** Owner: every project. Client: only projects they are a member of (project_clients). */
async function canAccessProject(user, projectId) {
  if (!user || Number(user.is_active) !== 1) return false;
  if (user.role === 'owner') return (await db.one('SELECT 1 FROM projects WHERE id = ?', [projectId])) !== null;
  if (user.role !== 'client') return false;
  return (await db.one('SELECT 1 FROM project_clients WHERE project_id = ? AND client_id = ?', [projectId, Number(user.id)])) !== null;
}

module.exports = { canAccessProject };
