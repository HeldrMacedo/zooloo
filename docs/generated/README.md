# docs/generated

Arquivos gerados por script — não editar à mão. A pasta não é servida pelo Apache (`.htaccess`).

- `schema.sql` — schema completo do banco `applications` (tabelas, funções, triggers), sem dados.
  Gerar no host com `bash scripts/exportar-schema.sh`. A versão do PostgreSQL e do `pg_dump` está
  no cabeçalho do arquivo. Quando atualizar e como restaurar:
  [schema-banco.md](../references/schema-banco.md#schema-versionado).
