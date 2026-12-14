import config from 'lib/env';
import type { NextApiRequest, NextApiResponse } from 'next';
import saml from '@boxyhq/saml20';
import { isAllowedEmail } from 'lib/allowed-domains';
import { getEntityId, parseNamespace } from 'lib/namespace';
import { claimsForEmail, defaultClaims, readCatalog } from 'lib/profiles';

export default async function handler(req: NextApiRequest, res: NextApiResponse) {
  if (req.method !== 'POST') {
    res.status(405).send(`Method ${req.method} Not Allowed`);
    return;
  }

  const parsed = parseNamespace(req.query);
  if (!parsed.ok) {
    return res.status(400).send('Invalid namespace');
  }

  const body = req.body ?? {};
  const { username, domain, audience, acsUrl, id, relayState } = body;

  if (typeof username === 'string' && username.includes('@')) {
    return res.status(400).send('username must not contain @');
  }

  const email =
    typeof username === 'string' && username !== '' && typeof domain === 'string' && domain !== ''
      ? `${username}@${domain}`
      : undefined;

  if (!email) {
    return res.status(400).send('email is required');
  }

  if (!isAllowedEmail(email, config.allowedEmailDomains)) {
    return res.status(403).send(`Only ${config.allowedEmailDomains.join(', ')} emails are allowed`);
  }

  const loaded = readCatalog(process.env.SAML_PROFILES_PATH);
  if (loaded.status === 'invalid') {
    return res.status(500).send('SAML profile catalog is invalid');
  }

  const claims = loaded.status === 'ready' ? claimsForEmail(email, loaded.catalog) : defaultClaims(email);

  const xmlSigned = await saml.createSAMLResponse({
    issuer: getEntityId(config.entityId, parsed.namespace),
    audience,
    acsUrl,
    requestId: id,
    claims,
    privateKey: config.privateKey,
    publicKey: config.publicKey,
  });

  const encodedSamlResponse = Buffer.from(xmlSigned).toString('base64');
  const html = saml.createPostForm(acsUrl, [
    ...(relayState ? [{ name: 'RelayState', value: relayState }] : []),
    { name: 'SAMLResponse', value: encodedSamlResponse },
  ]);

  res.send(html);
}
