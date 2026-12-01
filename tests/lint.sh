#!/usr/bin/env bash
# Syntax-check every PHP file in the add-on with `php -l`, and fail on any
# warning or deprecation PHP reports while reading them too. PHP 8.4 and 8.5
# deprecate things older PHP took without a word (implicitly nullable
# parameters, for one), and the app image can pick either.
# Requires: php-cli (any version >= 8.0. The add-on ships PHP 8.4, or 8.3 or
# 8.5 when its Alpine has no 8.4).
set -euo pipefail
cd "$(dirname "$0")/.."

fail=0
while IFS= read -r -d '' file; do
    if ! out=$(php -d error_reporting=-1 -d display_errors=stderr -d log_errors=0 -l "$file" 2>&1); then
        echo "$out" >&2
        fail=1
    # PHP's own startup messages ("in Unknown on line 0", like the JIT
    # notice on GitHub's runners) aren't from BUD's code
    elif grep -E '^(PHP )?(Deprecated|Warning|Notice|Fatal error|Parse error):' <<< "$out" | grep -qv 'in Unknown on line 0'; then
        echo "$out" >&2
        fail=1
    fi
done < <(find bud_addon/files -name '*.php' -print0)

if [ "$fail" -ne 0 ]; then
    echo "PHP lint FAILED" >&2
    exit 1
fi
echo "PHP lint OK"
