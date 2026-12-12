#!/usr/bin/env bash
# Pull the staging clone, copy changed dashboard files into /var/www, apply migrations, rebuild the React webs.
# Usage: bash /var/www/scripts/build-webs.sh [--dry-run] [--all]
set -euo pipefail

STAGING="${SPECTER_STAGING:-/opt/specter-staging/BotOfTheSpecter}"
WEB="${SPECTER_WEB:-/var/www}"
# Repo folders deployed to the same name under the web root. config/ is left out: it holds live keys.
FOLDERS=(dashboard dashboard-ui lib migrations scripts)

OWNER="${SPECTER_OWNER:-www-data:www-data}"
# Sites checked after a deploy
SITES="${SPECTER_SITES:-https://dashboard.botofthespecter.com/ https://beta.dashboard.botofthespecter.com/ https://beta.admin.botofthespecter.com/}"

# This runs as root inside trees the web user can write to, so never go through a symlink there
no_symlinks() {
    local path="$WEB" part
    local -a parts
    IFS=/ read -r -a parts <<< "$1"
    for part in "${parts[@]}"; do
        path="$path/$part"
        if [ -L "$path" ]; then echo "  REFUSED $path is a symlink" >&2; return 1; fi
    done
}

# Everything runs inside main so this script can safely overwrite itself
main() {
    local dry=0 all=0 arg
    for arg in "$@"; do
        case "$arg" in
            --dry-run) dry=1 ;;
            --all) all=1 ;;
            *) echo "Unknown option: $arg" >&2; exit 2 ;;
        esac
    done
    umask 022
    trap 'echo "==> FAILED: deploy stopped, the new commit was NOT recorded. Fix the error above and run again." >&2' ERR

    cd "$STAGING" || { echo "No staging clone at $STAGING" >&2; exit 1; }
    # Last commit that was fully deployed, so a failed run is retried next time
    local state from to
    state="$(git rev-parse --git-dir)/specter-deployed"
    if [ -f "$state" ]; then from="$(cat "$state")"; else from="$(git rev-parse HEAD)"; fi

    echo "==> git pull"
    git pull --ff-only
    to="$(git rev-parse HEAD)"

    local list
    list="$(mktemp)"
    trap "rm -f '$list'" EXIT
    if [ "$all" = 1 ]; then
        git ls-files -z -- "${FOLDERS[@]}" | while IFS= read -r -d '' f; do printf 'A\0%s\0' "$f"; done > "$list"
    else
        git diff --name-status --no-renames -z "$from" "$to" > "$list"
    fi

    local status file top copied=0 removed=0 ui=0 deps=0
    local -a skipped=() owned=()
    echo "==> Changes ${from:0:9} -> ${to:0:9}"
    while IFS= read -r -d '' status && IFS= read -r -d '' file; do
        top="${file%%/*}"
        if [[ " ${FOLDERS[*]} " != *" $top "* || "$file" != */* ]]; then
            skipped+=("$file")
            continue
        fi
        [ "$dry" = 1 ] || no_symlinks "$file"
        if [ "$status" = D ]; then
            echo "  remove  $WEB/$file"
            [ "$dry" = 1 ] || rm -f -- "$WEB/$file"
            removed=$((removed + 1))
        else
            echo "  copy    $WEB/$file"
            if [ "$dry" = 0 ]; then
                mkdir -p -- "$(dirname -- "$WEB/$file")"
                cp --remove-destination -- "$file" "$WEB/$file"
                # Only the dashboard goes to the web user: the other folders hold code that root runs
                if [ "$top" = dashboard ]; then owned+=("$WEB/$file" "$(dirname -- "$WEB/$file")"); fi
            fi
            copied=$((copied + 1))
        fi
        case "$file" in
            dashboard-ui/package.json) ui=1; deps=1 ;;
            dashboard-ui/*) ui=1 ;;
        esac
    done < "$list"
    echo "==> $copied copied, $removed removed"

    if [ "${#skipped[@]}" -gt 0 ]; then
        echo "==> Changed but NOT deployed by this script:"
        printf '  %s\n' "${skipped[@]}"
    fi

    if [ "$dry" = 1 ]; then
        echo "==> Dry run: nothing copied or built"
        return
    fi

    echo "==> Applying pending migrations"
    local mig_out mig_rc=0
    local -a as_web=()
    # The runner lives in the web-writable dashboard folder, so never execute it as root
    if [ "$(id -u)" = 0 ]; then as_web=(runuser -u "${OWNER%%:*}" --); fi
    mig_out="$("${as_web[@]}" php "$WEB/scripts/apply_migrations.php" "$WEB" 2>&1)" || mig_rc=$?
    echo "$mig_out"

    if [ "$ui" = 1 ]; then
        no_symlinks dashboard-ui
        no_symlinks beta-dashboard
        no_symlinks beta-admin
        cd "$WEB/dashboard-ui"
        if [ "$deps" = 1 ] || [ ! -d node_modules ]; then
            echo "==> Installing packages"
            npm install
        fi
        echo "==> Building dashboard (beta-dashboard)"
        npm run build
        echo "==> Building admin panel (beta-admin)"
        npm run build:admin
        cd "$STAGING"
    else
        echo "==> No dashboard-ui changes, nothing to build"
    fi

    echo "==> Fixing ownership"
    local dir own_ok=1 site_ok=1 site code
    for dir in "$WEB/beta-dashboard" "$WEB/beta-admin"; do
        if [ -d "$dir" ] && [ ! -L "$dir" ]; then chown -R -P -h "$OWNER" "$dir" || own_ok=0; fi
    done
    local path
    for path in "${owned[@]}"; do
        if [ -e "$path" ]; then chown -h "$OWNER" "$path" || own_ok=0; fi
    done

    echo "==> Checking the sites answer"
    local -a results=()
    for site in $SITES; do
        code="$(curl -s -o /dev/null -w '%{http_code}' --max-time 20 "$site" || true)"
        # A sign-in redirect or refusal still proves the site is up
        case "$code" in
            2??|3??|401|403) results+=("  [OK]     $site answered HTTP $code") ;;
            *) results+=("  [FAILED] $site answered HTTP $code"); site_ok=0 ;;
        esac
    done

    echo "$to" > "$state"

    echo
    echo "==> Confirmation"
    if [ "$own_ok" = 1 ]; then echo "  [OK]     Ownership set to $OWNER"; else echo "  [FAILED] Ownership could not be set to $OWNER (run as root)"; fi
    printf '%s\n' "${results[@]}"
    echo "  [OK]     Deployed commit recorded: ${to:0:9} $(git log -1 --format=%s "$to")"
    if [ -n "$mig_out" ]; then echo "$mig_out"; else echo "  [FAILED] Migrations could not be run"; fi
    if [ "$own_ok" = 0 ] || [ "$site_ok" = 0 ] || { [ "$mig_rc" != 0 ] && [ "$mig_rc" != 2 ]; }; then
        echo "==> Finished with problems, see FAILED above"
        trap - ERR
        exit 3
    fi
    echo "==> Done"
}
# Braces make bash read both lines before main runs, so a self-update cannot shift what comes next
{ main "$@"; exit; }
