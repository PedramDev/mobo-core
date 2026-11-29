#!/usr/bin/env bash
# Probe release 10.33.68 test run: lint every shipped PHP file, then every test,
# on each PHP binary given (default: WAMP PHP 7.4.33 and 8.3.14).
# Usage: tests-dev/probe-10.33.68/run-all.sh [php-binary ...]
set -u
here="$(cd "$(dirname "$0")" && pwd)"
repo="$(cd "$here/../.." && pwd)"
plugin="$repo/wp-content/plugins/mobo-core"
if [ "$#" -eq 0 ]; then
	set -- /c/wamp64/bin/php/php7.4.33/php.exe /c/wamp64/bin/php/php8.3.14/php.exe
fi
status=0
for php in "$@"; do
	version="$("$php" -r 'echo PHP_VERSION;')"
	lint_ok=0; lint_fail=0
	while IFS= read -r -d '' f; do
		if "$php" -l "$f" >/dev/null 2>&1; then lint_ok=$((lint_ok + 1)); else lint_fail=$((lint_fail + 1)); echo "LINT FAIL ($version): $f"; fi
	done < <(find "$plugin" -name '*.php' -print0)
	echo "PHP $version lint: $lint_ok ok, $lint_fail failed"
	[ "$lint_fail" -eq 0 ] || status=1
	for t in "$here"/*-test.php; do
		out="$("$php" "$t" 2>&1)"; rc=$?
		summary="$(printf '%s\n' "$out" | tail -n 1)"
		echo "PHP $version $(basename "$t"): $summary (exit $rc)"
		if [ "$rc" -ne 0 ]; then status=1; printf '%s\n' "$out" | grep -E 'FAIL|Fatal|Warning|Deprecated|Notice' | head -20; fi
		if printf '%s\n' "$out" | grep -qE 'Deprecated|Warning:|Notice:'; then status=1; echo "  (PHP warnings/deprecations printed)"; fi
	done
done
exit $status
