#!/bin/sh
set -eu

root=$(CDPATH= cd -- "$(dirname "$0")/.." && pwd)
target="$root/.mocksaml.env"

if [ -f "$target" ]; then
    exit 0
fi

tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT

openssl req -x509 -newkey rsa:2048 \
    -keyout "$tmp/key.pem" \
    -out "$tmp/public.crt" \
    -sha256 -days 3650 -nodes \
    -subj "/CN=localhost" >/dev/null 2>&1

public=$(base64 -w 0 "$tmp/public.crt")
private=$(base64 -w 0 "$tmp/key.pem")

umask 077
cat > "$target" <<EOF
PUBLIC_KEY=$public
PRIVATE_KEY=$private
EOF
