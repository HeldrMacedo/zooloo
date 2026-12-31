#!/usr/bin/env bash
# Cria o banco `teste` do zero: docs/generated/schema.sql + tests/integration/seed.sql.
# Falha se o banco já existir; não apaga nada. Usa as variáveis do psql (PGHOST, PGUSER, PGPASSWORD).
#
# Uso: PGHOST=... PGUSER=... PGPASSWORD=... bash scripts/criar-banco-teste.sh   (a CI roda isto a cada PR)
set -euo pipefail

raiz="$(cd "$(dirname "$0")/.." && pwd)"

psql -v ON_ERROR_STOP=1 -q -d postgres -c 'CREATE DATABASE teste TEMPLATE template0'
psql -v ON_ERROR_STOP=1 -q -d teste -f "$raiz/docs/generated/schema.sql" > /dev/null
psql -v ON_ERROR_STOP=1 -q -d teste -f "$raiz/tests/integration/seed.sql"
# schema.sql não traz papéis nem permissões; as migrations do site são idempotentes.
psql -v ON_ERROR_STOP=1 -q -d teste -f "$raiz/app/migrations/2026-12-29_site_servico.sql"
psql -v ON_ERROR_STOP=1 -q -d teste -f "$raiz/app/migrations/2026-12-30_site_conta.sql"
psql -v ON_ERROR_STOP=1 -q -d teste -f "$raiz/app/migrations/2026-12-30_site_notificacao.sql"
psql -v ON_ERROR_STOP=1 -q -d teste -f "$raiz/app/migrations/2026-12-31_site_carteira.sql"
psql -v ON_ERROR_STOP=1 -q -d teste -f "$raiz/app/migrations/2026-12-31_site_carteira_estorno.sql"
psql -v ON_ERROR_STOP=1 -q -d teste -f "$raiz/app/migrations/2026-12-31_site_jogos.sql"
echo 'banco teste criado'
