#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
root="$PWD"
[[ "${SOKNA_DISPOSABLE_DB:-}" == YES ]] || { echo 'Disposable DB opt-in required' >&2; exit 1; }
work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT
mkdir -p "$work/"{src,migrations,qa}
cp src/{Runtime,Registration,TicketDelivery}.php "$work/src/"
cp migrations/00[12345]*.sql "$work/migrations/"
cp migrations/00[6789]*.sql "$work/qa/"
cp qa/{test_pdo,test_registration_pdo,test_ticket_pdo}.php "$work/qa/"
status=0
php "$work/qa/test_ticket_pdo.php" || status=1
for f in pdo-results.json registration-pdo-results.json ticket-pdo-results.json; do
 if [[ -f "$work/qa/$f" ]]; then cp "$work/qa/$f" "$root/qa/$f"; else status=1; fi
done
exit "$status"
