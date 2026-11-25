/** Cross-process SQLite model of the claim/consume compare-and-swap protocol. */
'use strict';
const { DatabaseSync } = require('node:sqlite');
const { spawn } = require('node:child_process');
const { mkdtempSync, unlinkSync, rmdirSync } = require('node:fs');
const { tmpdir } = require('node:os');
const { join } = require('node:path');
const { randomBytes, createHash } = require('node:crypto');
const assert = require('node:assert/strict');

if (process.argv[2] === 'worker') {
  const db = new DatabaseSync(process.argv[3]);
  db.exec('PRAGMA busy_timeout=10000');
  const mode = process.argv[4];
  const secret = process.argv[5] || randomBytes(32).toString('hex');
  const hash = createHash('sha256').update(secret).digest('hex');
  const changed = mode === 'prepare'
    ? db.prepare('INSERT OR IGNORE INTO slots(reservation_id, active_slot, attempt_key) VALUES(1,1,?)').run(secret).changes
    : mode === 'claim'
    ? db.prepare("UPDATE attempt SET status='unknown', auth_hash=? WHERE id=1 AND status='prepared' AND auth_hash='' ").run(hash).changes
    : db.prepare("UPDATE attempt SET auth_hash='' WHERE id=1 AND status='unknown' AND auth_hash=?").run(hash).changes;
  db.close();
  process.stdout.write(JSON.stringify({ changed, secret: changed && mode === 'claim' ? secret : undefined }));
} else {
  const dir = mkdtempSync(join(tmpdir(), 'lcda-dispatch-race-'));
  const path = join(dir, 'claims.sqlite');
  const db = new DatabaseSync(path);
  db.exec("CREATE TABLE attempt(id INTEGER PRIMARY KEY, status TEXT NOT NULL, auth_hash TEXT NOT NULL); INSERT INTO attempt VALUES(1,'prepared',''); CREATE TABLE slots(reservation_id INTEGER NOT NULL, active_slot INTEGER, attempt_key TEXT NOT NULL, UNIQUE(reservation_id, active_slot))");
  const worker = (mode, secret) => new Promise((resolve, reject) => {
    const child = spawn(process.execPath, [__filename, 'worker', path, mode, secret || ''],
      { env: { ...process.env, NODE_NO_WARNINGS: '1' } });
    let output = ''; let errors = '';
    child.stdout.on('data', data => { output += data; });
    child.stderr.on('data', data => { errors += data; });
    child.on('exit', code => code === 0 ? resolve(JSON.parse(output)) : reject(new Error(errors)));
  });
  (async () => {
    for (let round = 0; round < 8; round++) {
      db.exec('DELETE FROM slots');
      const prepares = await Promise.all(Array.from({ length: 6 }, () => worker('prepare')));
      assert.equal(prepares.filter(result => result.changed === 1).length, 1, 'one active attempt per reservation');
      db.exec("UPDATE attempt SET status='prepared', auth_hash='' WHERE id=1");
      const claims = await Promise.all(Array.from({ length: 6 }, () => worker('claim')));
      assert.equal(claims.filter(result => result.changed === 1).length, 1, 'one cross-process claim winner');
      const secret = claims.find(result => result.changed === 1).secret;
      const consumes = await Promise.all(Array.from({ length: 6 }, () => worker('consume', secret)));
      assert.equal(consumes.filter(result => result.changed === 1).length, 1, 'one cross-process consumption');
      assert.equal(db.prepare('SELECT auth_hash FROM attempt WHERE id=1').get().auth_hash, '', 'authorization erased');
    }
    process.stdout.write('dispatch race: 8 cross-process claim/consume rounds passed\n');
  })().catch(error => { process.stderr.write(error.stack + '\n'); process.exitCode = 1; })
    .finally(() => { db.close(); unlinkSync(path); rmdirSync(dir); });
}
