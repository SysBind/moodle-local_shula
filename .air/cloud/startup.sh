#!/usr/bin/env bash
set -euo pipefail

export DEBIAN_FRONTEND=noninteractive

REPO_DIR="$(pwd)"
CI_ROOT="${HOME}/.moodle-ci"
CI_DIR="${CI_ROOT}/ci"
MOODLE_DIR="${CI_ROOT}/moodle"
DATA_DIR="${CI_ROOT}/moodledata"
PLUGIN_TARGET="${MOODLE_DIR}/public/local/shula"
INSTALL_MARKER="${CI_ROOT}/.moodle_503_installed"

# 1. Install PHP, extensions, PostgreSQL, Composer, and utilities if missing.
if ! command -v php >/dev/null 2>&1 || ! command -v psql >/dev/null 2>&1 || ! command -v composer >/dev/null 2>&1; then
    sudo apt-get update -qq
    sudo apt-get install -y --no-install-recommends \
        php-cli php-curl php-gd php-intl php-mbstring php-pgsql \
        php-soap php-xml php-zip php-bcmath php-pcov php-readline php-sqlite3 \
        postgresql locales composer unzip curl ca-certificates git
fi

# 2. Configure PHP CLI settings to match CI.
PHP_VER="$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')"
PHP_INI_FILE="/etc/php/${PHP_VER}/cli/conf.d/99-moodle-ci.ini"
if [ ! -f "${PHP_INI_FILE}" ]; then
    printf "max_input_vars=5000\nopcache.enable_cli=1\nopcache.jit=disable\n" | sudo tee "${PHP_INI_FILE}" >/dev/null
fi

# 3. Generate en_AU.UTF-8 locale required by Moodle tests.
if ! locale -a 2>/dev/null | grep -qi '^en_AU\.utf8$'; then
    sudo locale-gen en_AU.UTF-8
fi

# 4. Configure PostgreSQL trust authentication and ensure it is running.
PG_VER="$(pg_lsclusters -h | awk '{print $1; exit}')"
PG_HBA="/etc/postgresql/${PG_VER}/main/pg_hba.conf"
if ! sudo grep -qF "# moodle-ci-trust" "${PG_HBA}" 2>/dev/null; then
    printf "# moodle-ci-trust\nlocal\tall\tall\t\t\t\t\ttrust\nhost\tall\tall\t\t127.0.0.1/32\t\ttrust\nhost\tall\tall\t\t::1/128\t\t\ttrust\n" | sudo tee "${PG_HBA}" >/dev/null
    if pg_isready -h 127.0.0.1 -p 5432 >/dev/null 2>&1; then
        sudo pg_ctlcluster "${PG_VER}" main reload
    fi
fi

if ! pg_isready -h 127.0.0.1 -p 5432 >/dev/null 2>&1; then
    sudo pg_ctlcluster "${PG_VER}" main start
fi

# 5. Ensure NVM directory is writable so moodle-plugin-ci can install Moodle's Node version.
if [ -d /usr/local/nvm ] && [ ! -w /usr/local/nvm ]; then
    sudo chown -R "$(id -un):$(id -gn)" /usr/local/nvm
fi

# 6. Install Google Chrome only when Behat features are present.
if [ -d "${REPO_DIR}/tests/behat" ] && ! command -v google-chrome >/dev/null 2>&1; then
    CHROME_DEB="/tmp/google-chrome-stable_current_amd64.deb"
    curl -fsSL -o "${CHROME_DEB}" https://dl.google.com/linux/direct/google-chrome-stable_current_amd64.deb
    sudo apt-get install -y --no-install-recommends "${CHROME_DEB}"
    rm -f "${CHROME_DEB}"
fi

# 7. Install moodlehq/moodle-plugin-ci (^4) outside the repository working tree.
if [ ! -x "${CI_DIR}/bin/moodle-plugin-ci" ]; then
    mkdir -p "${CI_ROOT}"
    composer create-project -n --no-dev --prefer-dist moodlehq/moodle-plugin-ci "${CI_DIR}" ^4
fi

export PATH="${CI_DIR}/bin:${CI_DIR}/vendor/bin:${PATH}"

# 8. Install Moodle 5.3 + plugin + PHPUnit (and Behat if features exist).
if [ ! -f "${INSTALL_MARKER}" ]; then
    psql -U postgres -h 127.0.0.1 -d postgres -c 'DROP DATABASE IF EXISTS "moodle";' >/dev/null 2>&1 || true
    rm -rf "${MOODLE_DIR}" "${DATA_DIR}"

    if ! (cd "${CI_ROOT}" && DB=pgsql MOODLE_BRANCH=MOODLE_503_STABLE moodle-plugin-ci install \
        --plugin "${REPO_DIR}" \
        --moodle "${MOODLE_DIR}" \
        --data "${DATA_DIR}" \
        --db-host=127.0.0.1); then
        echo "Warning: moodle-plugin-ci install failed (e.g. esm.sh blocked during npm postinstall); falling back to PHPUnit initialization." >&2
        if [ -d "${MOODLE_DIR}" ]; then
            (cd "${MOODLE_DIR}" && composer install --no-interaction --prefer-dist)
            if [ -d "${MOODLE_DIR}/public/local" ]; then
                rm -rf "${PLUGIN_TARGET}"
                ln -s "${REPO_DIR}" "${PLUGIN_TARGET}"
            fi
            (cd "${MOODLE_DIR}" && php public/admin/tool/phpunit/cli/init.php)
        fi
    fi

    touch "${INSTALL_MARKER}"
fi

# Symlink repository into Moodle so agent edits are immediately reflected in CI/PHPUnit runs.
if [ -d "${MOODLE_DIR}/public/local" ] && [ ! -L "${PLUGIN_TARGET}" ]; then
    rm -rf "${PLUGIN_TARGET}"
    ln -s "${REPO_DIR}" "${PLUGIN_TARGET}"
fi

# 9. Persist environment variables for the agent session.
BASHRC_MARKER="# moodle-local_shula air cloud environment"
if ! grep -qF "${BASHRC_MARKER}" "${HOME}/.bashrc" 2>/dev/null; then
    cat >> "${HOME}/.bashrc" <<EOF

${BASHRC_MARKER}
export PATH="${CI_DIR}/bin:${CI_DIR}/vendor/bin:\$PATH"
export DB="pgsql"
export MOODLE_BRANCH="MOODLE_503_STABLE"
export MOODLE_DIR="${MOODLE_DIR}"
export PLUGIN_DIR="${PLUGIN_TARGET}"
EOF
fi
