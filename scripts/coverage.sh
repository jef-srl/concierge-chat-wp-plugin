#!/usr/bin/env bash
# La coverage non può scendere sotto il minimo scritto in coverage.txt, e il minimo può solo salire.
#
#   scripts/coverage.sh 91.25
#
# In locale alza il minimo quando i test migliorano: il file va nel commit. Nelle pipeline (CI=true)
# non scrive nulla. Con BASE_REF, per esempio origin/main, rifiuta anche un minimo più basso di quello.
set -euo pipefail
cd "$(dirname "$0")/.."

measured=$1
minimum=$(<coverage.txt)
below() { awk -v a="$1" -v b="$2" 'BEGIN { exit !(a + 0 < b + 0) }'; }

if [[ -n ${BASE_REF:-} ]]; then
  base=$(git show "$BASE_REF:./coverage.txt" 2>/dev/null || echo 0)
  if below "$minimum" "$base"; then
    echo "Il minimo di coverage è sceso da $base% a $minimum%: ripristina coverage.txt." >&2
    exit 1
  fi
fi

echo "Coverage: $measured% (minimo $minimum%)"
if below "$measured" "$minimum"; then
  echo "La coverage è scesa: aggiungi i test che mancano." >&2
  exit 1
fi

# Un decimo di margine: qualche riga dipende dai tempi dei servizi.
raised=$(awk -v m="$measured" 'BEGIN { printf "%.1f", int(m * 10 - 1) / 10 }')
if [[ ${CI:-} != true ]]; then
  if below "$minimum" "$raised"; then
    echo "$raised" >coverage.txt
    echo "Minimo alzato a $raised%: aggiungi coverage.txt al commit."
  fi
elif below "$minimum" "$(awk -v r="$raised" 'BEGIN { print r - 0.4 }')"; then
  echo "La coverage è salita: esegui i controlli in locale e aggiungi coverage.txt al commit." >&2
  exit 1
fi
