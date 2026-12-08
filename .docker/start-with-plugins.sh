#!/bin/sh
set -eu

BAKED_DIR="/opt/leantime-baked-plugins"
TARGET_DIR="/var/www/html/app/Plugins"

if [ -d "${BAKED_DIR}" ]; then
    mkdir -p "${TARGET_DIR}"
    for plugin_path in "${BAKED_DIR}"/*; do
        [ -d "${plugin_path}" ] || continue
        plugin_name="$(basename "${plugin_path}")"
        rm -rf "${TARGET_DIR:?}/${plugin_name}"
        cp -a "${plugin_path}" "${TARGET_DIR}/${plugin_name}"
    done
    # Invalidate cached Blade view namespace manifest so newly synced plugin views register immediately.
    rm -f /var/www/html/storage/framework/viewPaths.php
fi

exec /start.sh
