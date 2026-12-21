-- CR-01: IDs de mov_jb e mov_jb_sorteio passam a vir da sequência do PostgreSQL (MovJb e MovJbSorteio
-- com IDPOLICY = 'serial'). Com 'max', duas vendas simultâneas liam o mesmo MAX(id)+1 e uma falhava na PK.
-- Plano: docs/exec-plans/active/2026-12-15-p1-vendas-concorrentes.md
--
-- As tabelas foram populadas com IDs explícitos (migração do legado, MAX+1 do Adianti) e a sequência
-- pode estar atrás do MAX(id) (em `applications`, jb_id: sequência em 1, MAX 12). Esta migration só
-- avança a sequência até o MAX(id); nunca a recua. Idempotente: reaplicar não muda nada.
--
-- Publicação coordenada (ESCRITAS SUSPENSAS):
--   1. pare as vendas (o backend antigo grava por MAX+1; o novo, pela sequência — os dois juntos
--      colidem), aplique esta migration e publique o backend novo antes de reabrir as vendas;
--   2. o LOCK abaixo segura qualquer gravação em mov_jb / mov_jb_sorteio até o fim da migration.
-- Reversão: volte o backend (IDPOLICY = 'max'); a sequência avançada não atrapalha o MAX+1. Nunca
-- rode backend antigo e novo ao mesmo tempo. mov_jb_sort_palpite já usa a sequência (trigger
-- func_trg_mv_jb_sorteio_atualiza_palpites insere sem informar o ID); mov_sorteio idem.

BEGIN;

LOCK TABLE mov_jb, mov_jb_sorteio, mov_jb_sort_palpite IN SHARE ROW EXCLUSIVE MODE;

DO $$
DECLARE
    alvo  record;
    maior bigint;
    atual bigint;
BEGIN
    FOR alvo IN
        SELECT * FROM (VALUES
            ('mov_jb', 'jb_id'),
            ('mov_jb_sorteio', 'jb_sorteio_id'),
            ('mov_jb_sort_palpite', 'jb_palpites_id')
        ) AS t(tabela, coluna)
    LOOP
        EXECUTE format('SELECT COALESCE(MAX(%I), 0) FROM %I', alvo.coluna, alvo.tabela) INTO maior;
        EXECUTE format('SELECT last_value FROM %s', pg_get_serial_sequence(alvo.tabela, alvo.coluna)) INTO atual;
        -- a próxima emissão fica acima de qualquer ID existente; sequência já adiante não recua
        IF maior >= atual THEN
            PERFORM setval(pg_get_serial_sequence(alvo.tabela, alvo.coluna), maior, true);
        END IF;
    END LOOP;
END $$;

COMMIT;
