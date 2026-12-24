-- A02: valor mínimo por modalidade (app-base: numValorMinimoAposta e numValorMinimoPule). Nulo = sem mínimo.
ALTER TABLE cad_modalidade ADD COLUMN IF NOT EXISTS valor_minimo_premio numeric(15,2);
ALTER TABLE cad_modalidade ADD COLUMN IF NOT EXISTS valor_minimo_aposta numeric(15,2);
ALTER TABLE cad_modalidade DROP CONSTRAINT IF EXISTS ck_modalidade_valor_minimo;
ALTER TABLE cad_modalidade ADD CONSTRAINT ck_modalidade_valor_minimo CHECK (
    (valor_minimo_premio IS NULL OR valor_minimo_premio > 0)
    AND (valor_minimo_aposta IS NULL OR valor_minimo_aposta > 0)
);

-- A08: o item da milhar brinde automática é da modalidade Milhar Brinde (jogo 20, `MB`). Criada inativa:
-- o app a mostra desabilitada e a venda avulsa é recusada; a concessão depende só de cfg_parametros.
INSERT INTO cad_modalidade (modalidade_id, jogo_id, ordem, apresentacao, multiplicador, limite_descarga,
                            limite_palpite, limite_aceite, ativo)
SELECT (SELECT COALESCE(MAX(modalidade_id), 0) + 1 FROM cad_modalidade), j.jogo_id,
       (SELECT COALESCE(MAX(ordem), 0) + 1 FROM cad_modalidade), 'MILHAR BRINDE', 0, 0, 0, 0, 'N'
  FROM int_jogo j
 WHERE j.jogo_id = 20 AND NOT EXISTS (SELECT 1 FROM cad_modalidade m WHERE m.jogo_id = 20);

SELECT setval(pg_get_serial_sequence('cad_modalidade', 'modalidade_id'),
              GREATEST((SELECT COALESCE(MAX(modalidade_id), 1) FROM cad_modalidade),
                       (SELECT last_value FROM cad_modalidade_modalidade_id_seq)));
