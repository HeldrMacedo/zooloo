#!/usr/bin/env bash
# Cria o banco `teste` do zero: docs/generated/schema.sql + tests/integration/seed.sql.
# Falha se o banco já existir; não apaga nada. Usa as variáveis do psql (PGHOST, PGUSER, PGPASSWORD).
#
# Uso: PGHOST=... PGUSER=... PGPASSWORD=... bash scripts/criar-banco-teste.sh   (a CI roda isto a cada PR)
set -euo pipefail

raiz="$(cd "$(dirname "$0")/.." && pwd)"

psql -v ON_ERROR_STOP=1 -q -d postgres -c 'CREATE DATABASE teste TEMPLATE template0'
# schema.sql não traz papéis nem permissões, mas a segurança por linha cita o papel do site.
psql -v ON_ERROR_STOP=1 -q -d teste -c "DO \$\$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'zooloo_site') THEN CREATE ROLE zooloo_site LOGIN; END IF; END \$\$"
psql -v ON_ERROR_STOP=1 -q -d teste -f "$raiz/docs/generated/schema.sql" > /dev/null
psql -v ON_ERROR_STOP=1 -q -d teste -f "$raiz/tests/integration/seed.sql"
# As permissões vêm das migrations do site, que são idempotentes.
psql -v ON_ERROR_STOP=1 -q -d teste -f "$raiz/app/migrations/2026-12-29_site_servico.sql"
psql -v ON_ERROR_STOP=1 -q -d teste -f "$raiz/app/migrations/2026-12-30_site_conta.sql"
psql -v ON_ERROR_STOP=1 -q -d teste -f "$raiz/app/migrations/2026-12-30_site_notificacao.sql"
psql -v ON_ERROR_STOP=1 -q -d teste -f "$raiz/app/migrations/2026-12-31_site_carteira.sql"
psql -v ON_ERROR_STOP=1 -q -d teste -f "$raiz/app/migrations/2026-12-31_site_carteira_estorno.sql"
psql -v ON_ERROR_STOP=1 -q -d teste -f "$raiz/app/migrations/2026-12-31_site_jogos.sql"
psql -v ON_ERROR_STOP=1 -q -d teste -f "$raiz/app/migrations/2026-12-31_site_tabelas_da_banca.sql"
psql -v ON_ERROR_STOP=1 -q -d teste -f "$raiz/app/migrations/2027-01-01_site_painel.sql"
psql -v ON_ERROR_STOP=1 -q -d teste -f "$raiz/app/migrations/2027-01-02_site_comunidade.sql"
psql -v ON_ERROR_STOP=1 -q -d teste -f "$raiz/app/migrations/2027-01-04_site_jogos_graficos.sql"
echo 'banco teste criado'
