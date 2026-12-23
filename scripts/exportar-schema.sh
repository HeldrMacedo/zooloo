#!/usr/bin/env bash
# Exporta o schema (tabelas, funções, triggers; sem dados) para docs/generated/schema.sql.
# Rodar no host, depois de aplicar uma migration em `applications` e `teste`.
#
# Uso: bash scripts/exportar-schema.sh [banco] [arquivo]
set -euo pipefail

banco="${1:-applications}"
arquivo="${2:-$(dirname "$0")/../docs/generated/schema.sql}"
temporario="$arquivo.tmp"
trap 'rm -f "$temporario"' EXIT

# --restrict-key fixa: a padrão é aleatória e mudaria o arquivo a cada exportação.
# sed: o corpo da função guarda o fim de linha (CRLF ou LF) de quem aplicou a migration.
docker exec applications_db pg_dump -U postgres --schema-only --no-owner --no-privileges \
    --restrict-key=zooloo "$banco" | sed 's/\r$//' > "$temporario"

mv "$temporario" "$arquivo"
echo "$banco exportado para $arquivo"
