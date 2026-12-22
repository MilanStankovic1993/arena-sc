#!/usr/bin/env bash
set -euo pipefail

public_root="${1:?Prosledi putanju javnog direktorijuma}"
project_root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
asset="css/filament/admin/theme.css"
source="$project_root/public/$asset"
destination="$public_root/$asset"

test -f "$source"
test -d "$public_root"
if [ -f "$destination" ] && cmp -s -- "$source" "$destination"; then
    printf 'CSS za admin panel je već ažuran.\n'
    exit 0
fi

install -d -- "$(dirname -- "$destination")"
staged="$(mktemp "$destination.XXXXXX")"
trap 'rm -f -- "$staged"' EXIT
install -m 0644 -- "$source" "$staged"
mv -fT -- "$staged" "$destination"
printf 'CSS za admin panel je objavljen.\n'
