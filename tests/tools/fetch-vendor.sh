#!/bin/sh
# Fetch the Bootstrap, icon, font and TinyMCE files kept in public_html/inc/vendor.
#   fetch-vendor.sh [target-dir]
# For a new version, change the version and the SHA-256 here and in VENDOR.md.
set -eu
HERE=$(cd "$(dirname "$0")" && pwd)
DEST=${1:-$HERE/../../public_html/inc/vendor}
REGISTRY=https://registry.npmjs.org
TMP=$(mktemp -d "${TMPDIR:-/tmp}/telaen-vendor.XXXXXX")
echo "downloads kept in $TMP"

# fetch <dir> <tarball path> <sha256>: unpack a checked tarball into $TMP/<dir>
fetch() {
    curl -q -fsS --proto '=https' -A curl -o "$TMP/$1.tgz" "$REGISTRY/$2"
    sum=$(shasum -a 256 "$TMP/$1.tgz" | cut -d' ' -f1)
    if [ "$sum" != "$3" ]; then
        echo "$2: SHA-256 is $sum, not $3" >&2
        exit 1
    fi
    mkdir "$TMP/$1"
    tar -xzf "$TMP/$1.tgz" -C "$TMP/$1"
}

# take <dir> <file in package> <file in vendor>
take() {
    mkdir -p "$(dirname "$DEST/$3")"
    /bin/cp -f "$TMP/$1/package/$2" "$DEST/$3"
    chmod 644 "$DEST/$3"
}

fetch bootstrap bootstrap/-/bootstrap-5.3.9.tgz \
    06bdf78289c3c12ea99d40df84eedf6278c724c73eebf38f11f3a65b44ec8c94
fetch icons bootstrap-icons/-/bootstrap-icons-1.13.2.tgz \
    7b5960145e1ab14a49a117f96a9e5a54a94fdf07f21e302d9e4f88d73dd19f9c
fetch font @fontsource-variable/source-sans-3/-/source-sans-3-5.3.2.tgz \
    da1a5c9149222b5b58abdaf30866bcb4ef821bacf8d4302037b6e088f3300a19
fetch tinymce tinymce/-/tinymce-8.12.0.tgz \
    ac98a07dfd82d9bfb2541ab7f69fa41170652d888c895d7d2a5d2b7d8da15b73

take bootstrap dist/css/bootstrap.min.css bootstrap/bootstrap.min.css
take bootstrap dist/js/bootstrap.bundle.min.js bootstrap/bootstrap.bundle.min.js
take bootstrap LICENSE bootstrap/LICENSE
take icons font/bootstrap-icons.min.css bootstrap-icons/bootstrap-icons.min.css
take icons font/fonts/bootstrap-icons.woff2 bootstrap-icons/fonts/bootstrap-icons.woff2
take icons font/fonts/bootstrap-icons.woff bootstrap-icons/fonts/bootstrap-icons.woff
take icons LICENSE bootstrap-icons/LICENSE
for subset in latin latin-ext cyrillic greek; do
    take font "files/source-sans-3-$subset-wght-normal.woff2" "fonts/source-sans-3-$subset-wght-normal.woff2"
done
take font LICENSE fonts/OFL.txt
for file in tinymce.min.js themes/silver/theme.min.js models/dom/model.min.js icons/default/icons.min.js \
    plugins/lists/plugin.min.js plugins/link/plugin.min.js plugins/autolink/plugin.min.js \
    skins/ui/oxide/skin.min.css skins/ui/oxide/content.min.css skins/content/default/content.min.css \
    license.md notices.txt; do
    take tinymce "$file" "tinymce/$file"
done
