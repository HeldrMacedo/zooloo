-- B18: janela de venda dos jogos instantâneos por área (app-base: strHoraCobrancaInicialJI/FinalJI
-- da localidade). Hora de Brasília, inicial incluída e final excluída; as duas nulas = sem restrição.
ALTER TABLE cad_area ADD COLUMN IF NOT EXISTS instantaneo_hora_inicial time;
ALTER TABLE cad_area ADD COLUMN IF NOT EXISTS instantaneo_hora_final time;
ALTER TABLE cad_area DROP CONSTRAINT IF EXISTS cad_area_janela_instantaneo;
ALTER TABLE cad_area ADD CONSTRAINT cad_area_janela_instantaneo CHECK (
    (instantaneo_hora_inicial IS NULL) = (instantaneo_hora_final IS NULL)
    AND (instantaneo_hora_inicial IS NULL OR instantaneo_hora_inicial < instantaneo_hora_final)
);
