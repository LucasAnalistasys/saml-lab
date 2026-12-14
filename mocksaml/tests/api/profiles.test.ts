import assert from 'node:assert/strict';
import { mkdtempSync, writeFileSync } from 'fs';
import { tmpdir } from 'os';
import { join } from 'path';
import { describe, it } from 'node:test';
import saml from '@boxyhq/saml20';
import handler from 'pages/api/saml/auth';
import { readCatalog } from '../../lib/profiles';
import { extractRelayState, extractSamlResponse, idpCert, mockApi, sp } from '../helpers';

const shippedCatalog = join(__dirname, '../../../docker/mocksaml/profiles.json');

const login = (body: Record<string, unknown>) =>
  mockApi({
    method: 'POST',
    body: { audience: sp.entityId, acsUrl: sp.acsUrl, id: 'req-profile', relayState: 'relay-1', ...body },
  });

const withCatalog = async (path: string | undefined, body: Record<string, unknown>) => {
  const previous = process.env.SAML_PROFILES_PATH;
  if (path === undefined) {
    delete process.env.SAML_PROFILES_PATH;
  } else {
    process.env.SAML_PROFILES_PATH = path;
  }
  try {
    const { req, res } = login(body);
    await handler(req, res);
    return res;
  } finally {
    if (previous === undefined) {
      delete process.env.SAML_PROFILES_PATH;
    } else {
      process.env.SAML_PROFILES_PATH = previous;
    }
  }
};

const attributeMap = (xml: string): Record<string, string[]> => {
  const found: Record<string, string[]> = {};
  const pattern = /<saml:Attribute\b([^>]*?)(?:\/>|>([\s\S]*?)<\/saml:Attribute>)/g;
  for (const match of xml.matchAll(pattern)) {
    const name = match[1].match(/\bName="([^"]*)"/);
    if (!name) {
      continue;
    }
    const body = match[2] ?? '';
    found[name[1]] = [...body.matchAll(/<saml:AttributeValue\b[^>]*?(?:\/>|>([^<]*)<\/saml:AttributeValue>)/g)].map(
      (value) => value[1] ?? ''
    );
  }
  return found;
};

const nameIdText = (xml: string) => {
  const filled = xml.match(/<saml:NameID\b[^>]*>([^<]*)<\/saml:NameID>/);
  if (filled) {
    return filled[1];
  }
  return /<saml:NameID\b[^>]*\/>/.test(xml) ? '' : null;
};

const assertSigned = async (xml: string) => {
  assert.equal(xml.match(/<Signature[\s>]/g)?.length, 2);
  const profile = await saml.validate(xml, {
    publicKey: idpCert,
    audience: sp.entityId,
    inResponseTo: 'req-profile',
    recipient: sp.acsUrl,
  });
  assert.equal(profile.issuer, 'https://idp.test/entityid');
  return profile;
};

describe('catalog profiles', () => {
  it('reads the shipped catalog', () => {
    assert.equal(readCatalog(shippedCatalog).status, 'ready');
  });

  it('emits the simple profile without groups', async () => {
    const res = await withCatalog(shippedCatalog, { username: 'simples', domain: 'lab.local' });
    assert.equal(res._getStatusCode(), 200);
    const xml = extractSamlResponse(res._getData());
    await assertSigned(xml);
    const attributes = attributeMap(xml);
    assert.equal(nameIdText(xml), 'simples@lab.local');
    assert.deepEqual(attributes.email, ['simples@lab.local']);
    assert.deepEqual(attributes.firstName, ['Simples']);
    assert.deepEqual(attributes.lastName, ['Teste']);
    assert.equal(Object.hasOwn(attributes, 'groups'), false);
    assert.equal(extractRelayState(res._getData()), 'relay-1');
  });

  it('emits two known groups', async () => {
    const res = await withCatalog(shippedCatalog, { username: 'grupos', domain: 'lab.local' });
    const xml = extractSamlResponse(res._getData());
    await assertSigned(xml);
    assert.deepEqual(attributeMap(xml).groups, ['PZMAPP-9011', 'PZMAPP-9061']);
  });

  it('emits a department group', async () => {
    const res = await withCatalog(shippedCatalog, { username: 'departamento', domain: 'lab.local' });
    const xml = extractSamlResponse(res._getData());
    await assertSigned(xml);
    assert.deepEqual(attributeMap(xml).groups, ['PZMAPP-9081-12-2']);
  });

  it('emits an unknown group', async () => {
    const res = await withCatalog(shippedCatalog, { username: 'desconhecido', domain: 'lab.local' });
    const xml = extractSamlResponse(res._getData());
    await assertSigned(xml);
    assert.deepEqual(attributeMap(xml).groups, ['PZMAPP-0000']);
  });

  it('omits the email attribute and keeps a distinct NameID', async () => {
    const res = await withCatalog(shippedCatalog, { username: 'sem-email', domain: 'lab.local' });
    const xml = extractSamlResponse(res._getData());
    await assertSigned(xml);
    const attributes = attributeMap(xml);
    assert.equal(nameIdText(xml), 'nameid-sem-email@lab.local');
    assert.equal(Object.hasOwn(attributes, 'email'), false);
    assert.deepEqual(attributes.firstName, ['Sem']);
    assert.deepEqual(attributes.lastName, ['Email']);
  });

  it('emits an empty string and an empty attribute', async () => {
    const res = await withCatalog(shippedCatalog, { username: 'vazio', domain: 'lab.local' });
    const xml = extractSamlResponse(res._getData());
    await assertSigned(xml);
    const attributes = attributeMap(xml);
    assert.deepEqual(attributes.lastName, ['']);
    assert.deepEqual(attributes.groups, []);
  });

  it('emits alternate claim names', async () => {
    const res = await withCatalog(shippedCatalog, { username: 'uri', domain: 'lab.local' });
    const xml = extractSamlResponse(res._getData());
    await assertSigned(xml);
    const attributes = attributeMap(xml);
    assert.equal(Object.hasOwn(attributes, 'email'), false);
    assert.deepEqual(attributes['http://schemas.xmlsoap.org/ws/2005/05/identity/claims/emailaddress'], [
      'uri@lab.local',
    ]);
    assert.deepEqual(attributes['http://schemas.xmlsoap.org/ws/2005/05/identity/claims/givenname'], ['Uri']);
    assert.deepEqual(attributes['http://schemas.xmlsoap.org/ws/2005/05/identity/claims/surname'], ['Teste']);
    assert.deepEqual(attributes['http://schemas.microsoft.com/ws/2008/06/identity/claims/groups'], ['PZMAPP-9011']);
  });

  it('keeps the derived attributes for an identity that is not in the catalog', async () => {
    const res = await withCatalog(shippedCatalog, { username: 'sem-perfil', domain: 'example.com' });
    const xml = extractSamlResponse(res._getData());
    const profile = await assertSigned(xml);
    const attributes = attributeMap(xml);
    assert.equal(profile.claims.email, 'sem-perfil@example.com');
    assert.deepEqual(attributes.email, ['sem-perfil@example.com']);
    assert.deepEqual(attributes.firstName, ['sem-perfil']);
    assert.deepEqual(attributes.lastName, ['sem-perfil']);
    assert.match(attributes.id[0], /^[a-f0-9]{64}$/);
    assert.equal(Object.hasOwn(attributes, 'groups'), false);
  });

  it('ignores an email posted by the browser', async () => {
    const res = await withCatalog(shippedCatalog, {
      username: 'simples',
      domain: 'lab.local',
      email: 'outro@lab.local',
    });
    const xml = extractSamlResponse(res._getData());
    await assertSigned(xml);
    assert.equal(nameIdText(xml), 'simples@lab.local');
    assert.deepEqual(attributeMap(xml).email, ['simples@lab.local']);
  });

  it('ignores groups posted by the browser', async () => {
    const res = await withCatalog(shippedCatalog, {
      username: 'simples',
      domain: 'lab.local',
      groups: ['PZMAPP-0000'],
    });
    const xml = extractSamlResponse(res._getData());
    await assertSigned(xml);
    assert.equal(Object.hasOwn(attributeMap(xml), 'groups'), false);
  });

  it('ignores a posted email when the catalog file is missing', async () => {
    const dir = mkdtempSync(join(tmpdir(), 'mocksaml-missing-'));
    const res = await withCatalog(join(dir, 'absent.json'), {
      username: 'ada',
      domain: 'example.com',
      email: 'outro@example.com',
      groups: ['PZMAPP-9011'],
    });
    const xml = extractSamlResponse(res._getData());
    await assertSigned(xml);
    const attributes = attributeMap(xml);
    assert.deepEqual(attributes.email, ['ada@example.com']);
    assert.equal(Object.hasOwn(attributes, 'groups'), false);
  });

  it('returns 500 and no assertion for invalid JSON', async () => {
    const dir = mkdtempSync(join(tmpdir(), 'mocksaml-invalid-'));
    const path = join(dir, 'profiles.json');
    writeFileSync(path, '{');
    const res = await withCatalog(path, { username: 'ada', domain: 'example.com' });
    assert.equal(res._getStatusCode(), 500);
    assert.doesNotMatch(String(res._getData()), /SAMLResponse/);
  });

  it('returns 500 and no assertion for a malformed profile', async () => {
    const dir = mkdtempSync(join(tmpdir(), 'mocksaml-bad-profile-'));
    const path = join(dir, 'profiles.json');
    writeFileSync(
      path,
      JSON.stringify({
        'ada@example.com': { nameId: '', attributes: { email: 'ada@example.com' } },
      })
    );
    const res = await withCatalog(path, { username: 'ada', domain: 'example.com' });
    assert.equal(res._getStatusCode(), 500);
    assert.doesNotMatch(String(res._getData()), /SAMLResponse/);
  });
});
