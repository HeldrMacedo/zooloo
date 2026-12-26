-- Telefone do vendedor (DDD + número, só dígitos): vai preenchido no checkout do Pix, que o exige antes do pagamento.
-- Idempotente. Rodar na publicação antes do código.
ALTER TABLE cad_vendedor ADD COLUMN IF NOT EXISTS telefone character varying(11);
