#!/bin/sh
set -eu

root=$(CDPATH= cd -- "$(dirname "$0")/.." && pwd)
target="$root/simplesamlphp-config/metadata/saml20-idp-remote.php"
metadata_url="${MOCKSAML_METADATA_URL:-http://localhost:4000/api/saml/metadata}"

mkdir -p "$(dirname "$target")"
xml=$(mktemp)
trap 'rm -f "$xml"' EXIT
curl -fsS "$metadata_url" -o "$xml"
python3 - "$target" "$xml" <<'PY'
import sys
import xml.etree.ElementTree as ET

target, xml_path = sys.argv[1], sys.argv[2]
ns = {
    "md": "urn:oasis:names:tc:SAML:2.0:metadata",
    "ds": "http://www.w3.org/2000/09/xmldsig#",
}
root = ET.parse(xml_path).getroot()
entity_id = root.attrib["entityID"]
services = []
for node in root.findall(".//md:SingleSignOnService", ns):
    services.append((node.attrib["Binding"], node.attrib["Location"]))
cert = "".join(root.find(".//ds:X509Certificate", ns).text.split())
if not services or not cert:
    raise SystemExit("metadata sem SSO ou certificado")

lines = [
    "<?php",
    "",
    "/**",
    " * IdP remoto do laboratório: MockSAML.",
    " * Gerado por scripts/sync-mocksaml-metadata.sh a partir do metadata público.",
    " * Não há SingleLogoutService nesse IdP.",
    " */",
    f"$metadata[{entity_id!r}] = [",
    "    'name' => ['en' => 'MockSAML'],",
    "    'SingleSignOnService' => [",
]
for binding, location in services:
    lines.append("        [")
    lines.append(f"            'Binding' => {binding!r},")
    lines.append(f"            'Location' => {location!r},")
    lines.append("        ],")
lines += [
    "    ],",
    f"    'certData' => {cert!r},",
    "];",
    "",
]
open(target, "w").write("\n".join(lines))
print(entity_id)
PY
