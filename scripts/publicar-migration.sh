#!/usr/bin/env bash
# Guarda uma cópia do banco, confere que ela abre e só então aplica as migrations, na ordem dada. Para no primeiro erro:
# cada migration é uma transação, e a que falhou não deixa nada pela metade.
# Rodar antes de publicar o código que depende delas. Usa as variáveis do psql (PGHOST, PGUSER, PGPASSWORD, PGDATABASE).
#
# Uso: PGDATABASE=... bash scripts/publicar-migration.sh <pasta da cópia, fora da raiz web> <migration.sql> [...]
set -euo pipefail
umask 077 # a cópia tem dados pessoais

[ $# -ge 2 ] || { echo "Uso: PGDATABASE=... bash $0 <pasta da cópia> <migration.sql> [...]" >&2; exit 2; }
: "${PGDATABASE:?informe o banco em PGDATABASE}"
raiz="$(cd "$(dirname "$0")/.." && pwd -P)"
mkdir -p "$1"
pasta="$(cd "$1" && pwd -P)" # sem links: um deles poderia levar à raiz web
shift
case "$pasta/" in "$raiz"/*) echo "A cópia não pode ficar dentro de $raiz: a pasta é servida pela web." >&2; exit 2 ;; esac
for migration in "$@"; do
    [ -r "$migration" ] || { echo "Não achei $migration. Nada foi feito." >&2; exit 2; }
done

copia="$(mktemp "$pasta/$PGDATABASE-$(date +%Y%m%d-%H%M%S)-XXXXXX.dump")"
pg_dump -Fc -f "$copia" "$PGDATABASE"
pg_restore -f /dev/null "$copia" # lê tudo: arquivo cortado falha aqui
echo "Cópia conferida: $copia"

for migration in "$@"; do
    psql -X -q -v ON_ERROR_STOP=1 -f "$migration" || { echo "Falhou: $migration. Não publique o código." >&2; exit 1; }
    echo "Aplicada: $migration"
done
echo 'Agora publique o código.'
