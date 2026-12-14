import { createHash } from 'crypto';
import { readFileSync } from 'fs';

export type AttributeValue = string | string[];

export type Attributes = Record<string, AttributeValue>;

export type Profile = {
  nameId: string;
  attributes: Attributes;
};

export type Catalog = Record<string, Profile>;

export type CatalogRead = { status: 'absent' } | { status: 'ready'; catalog: Catalog } | { status: 'invalid' };

export type Claims = {
  email: string;
  raw: Attributes;
};

const recordKeys = new Set(['nameId', 'attributes']);

export function readCatalog(path: string | undefined): CatalogRead {
  if (path === undefined || path === '') {
    return { status: 'absent' };
  }

  let raw: string;
  try {
    raw = readFileSync(path, 'utf8');
  } catch (error) {
    const code = (error as NodeJS.ErrnoException).code;
    if (code === 'ENOENT') {
      return { status: 'absent' };
    }
    return { status: 'invalid' };
  }

  if (raw.trim() === '') {
    return { status: 'invalid' };
  }

  let parsed: unknown;
  try {
    parsed = JSON.parse(raw);
  } catch {
    return { status: 'invalid' };
  }

  const catalog = parseCatalog(parsed);
  if (catalog === null) {
    return { status: 'invalid' };
  }

  return { status: 'ready', catalog };
}

export function defaultClaims(email: string): Claims {
  const local = email.split('@')[0];

  return {
    email,
    raw: {
      id: createHash('sha256').update(email).digest('hex'),
      email,
      firstName: local,
      lastName: local,
    },
  };
}

export function claimsForEmail(email: string, catalog: Catalog): Claims {
  const profile = catalog[email];
  if (!profile) {
    return defaultClaims(email);
  }

  return {
    email: profile.nameId,
    raw: { ...profile.attributes },
  };
}

function parseCatalog(parsed: unknown): Catalog | null {
  if (parsed === null || typeof parsed !== 'object' || Array.isArray(parsed)) {
    return null;
  }

  const catalog: Catalog = {};
  for (const [email, record] of Object.entries(parsed)) {
    if (email === '') {
      return null;
    }
    const profile = parseProfile(record);
    if (profile === null) {
      return null;
    }
    catalog[email] = profile;
  }

  return catalog;
}

function parseProfile(record: unknown): Profile | null {
  if (record === null || typeof record !== 'object' || Array.isArray(record)) {
    return null;
  }

  const entries = Object.entries(record);
  if (!entries.every(([key]) => recordKeys.has(key))) {
    return null;
  }

  const nameId = (record as { nameId?: unknown }).nameId;
  const attributes = (record as { attributes?: unknown }).attributes;
  if (typeof nameId !== 'string' || nameId.length === 0) {
    return null;
  }
  if (!isAttributes(attributes)) {
    return null;
  }

  return { nameId, attributes };
}

function isAttributes(value: unknown): value is Attributes {
  if (value === null || typeof value !== 'object' || Array.isArray(value)) {
    return false;
  }

  return Object.entries(value).every(([key, item]) => key.length > 0 && isAttributeValue(item));
}

function isAttributeValue(value: unknown): value is AttributeValue {
  if (typeof value === 'string') {
    return true;
  }
  if (!Array.isArray(value)) {
    return false;
  }

  return value.every((item) => typeof item === 'string');
}
