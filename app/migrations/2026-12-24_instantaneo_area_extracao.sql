-- B20: os jogos instantâneos passam a respeitar cfg_area_extracao. Até aqui vendiam em toda área;
-- liga a extração instantânea a todas as áreas para nada parar de vender na publicação. A banca
-- desliga depois em Áreas x Extrações. Só age se a extração instantânea não tiver vínculo nenhum
-- (rodar de novo não religa área desligada, desde que reste uma ligada).
-- A sequência pode estar atrás dos ids (carga com id explícito).
SELECT setval('cfg_area_extracao_area_extracao_id_seq',
              (SELECT COALESCE(MAX(area_extracao_id), 0) + 1 FROM cfg_area_extracao), false);

INSERT INTO cfg_area_extracao (area_id, extracao_id, ativo)
SELECT a.area_id, e.extracao_id, true
  FROM cad_area a
 CROSS JOIN cad_extracao e
 WHERE e.extracao_instantanea = 'S'
   AND NOT EXISTS (SELECT 1 FROM cfg_area_extracao ae WHERE ae.extracao_id = e.extracao_id);
