import assert from 'node:assert/strict';
import { mkdtempSync, writeFileSync } from 'fs';
import { tmpdir } from 'os';
import { join } from 'path';
import { describe, it } from 'node:test';
import { claimsForEmail, defaultClaims, readCatalog, type Catalog } from '../../lib/profiles';

const writeCatalog = (contents: string) => {
  const dir = mkdtempSync(join(tmpdir(), 'mocksaml-profiles-'));
  const path = join(dir, 'profiles.json');
  writeFileSync(path, contents);
  return path;
};

const validProfile = {
  nameId: 'ada@lab.local',
  attributes: {
    email: 'ada@lab.local',
    groups: ['PZMAPP-9011'],
    lastName: '',
    emptyGroups: [],
  },
};

describe('readCatalog', () => {
  it('treats an unset path as no catalog', () => {
    assert.deepEqual(readCatalog(undefined), { status: 'absent' });
    assert.deepEqual(readCatalog(''), { status: 'absent' });
  });

  it('treats a missing file as no catalog', () => {
    const dir = mkdtempSync(join(tmpdir(), 'mocksaml-profiles-'));
    assert.deepEqual(readCatalog(join(dir, 'missing.json')), { status: 'absent' });
  });

  it('rejects an empty file', () => {
    assert.equal(readCatalog(writeCatalog('   \n')).status, 'invalid');
  });

  it('rejects invalid JSON', () => {
    assert.equal(readCatalog(writeCatalog('{')).status, 'invalid');
  });

  it('accepts strings, empty strings and empty arrays', () => {
    const read = readCatalog(writeCatalog(JSON.stringify({ 'ada@lab.local': validProfile })));
    assert.equal(read.status, 'ready');
    if (read.status !== 'ready') {
      return;
    }
    assert.deepEqual(read.catalog['ada@lab.local'].attributes.groups, ['PZMAPP-9011']);
    assert.equal(read.catalog['ada@lab.local'].attributes.lastName, '');
    assert.deepEqual(read.catalog['ada@lab.local'].attributes.emptyGroups, []);
  });

  it('rejects null, numbers, booleans, nested objects and unknown keys', () => {
    const cases = [
      { 'ada@lab.local': { nameId: 'ada@lab.local', attributes: { email: null } } },
      { 'ada@lab.local': { nameId: 'ada@lab.local', attributes: { email: 1 } } },
      { 'ada@lab.local': { nameId: 'ada@lab.local', attributes: { email: true } } },
      { 'ada@lab.local': { nameId: 'ada@lab.local', attributes: { email: { nested: 'x' } } } },
      { 'ada@lab.local': { nameId: 'ada@lab.local', attributes: { email: 'ada@lab.local' }, extra: true } },
      { 'ada@lab.local': { nameId: '', attributes: {} } },
      { 'ada@lab.local': { nameId: 'ada@lab.local', attributes: { '': 'x' } } },
      { 'ada@lab.local': { nameId: 'ada@lab.local', attributes: ['PZMAPP-9011'] } },
      [],
      null,
    ];
    for (const contents of cases) {
      assert.equal(readCatalog(writeCatalog(JSON.stringify(contents))).status, 'invalid');
    }
  });
});

describe('claimsForEmail', () => {
  const catalog: Catalog = {
    'sem-email@lab.local': {
      nameId: 'nameid-sem-email@lab.local',
      attributes: { firstName: 'Sem', lastName: 'Email' },
    },
  };

  it('keeps the derived identity when the email is not in the catalog', () => {
    assert.deepEqual(claimsForEmail('outro@example.com', catalog), defaultClaims('outro@example.com'));
  });

  it('uses nameId and does not copy it into the attributes', () => {
    const claims = claimsForEmail('sem-email@lab.local', catalog);
    assert.equal(claims.email, 'nameid-sem-email@lab.local');
    assert.deepEqual(claims.raw, { firstName: 'Sem', lastName: 'Email' });
    assert.equal(Object.hasOwn(claims.raw, 'email'), false);
    assert.equal(Object.hasOwn(claims.raw, 'nameId'), false);
  });
});
