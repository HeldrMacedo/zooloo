## Bugs do Zooloo

### TODO

### Corrigidos

- 15-11-2026: Tela editar modalidade -> ao clicar em editar modalidade o campo modalidade está vazio, com isso não consigo salvar a modalidade, pois ele apresenta a mensagem que o campo é obrigatório, como não posso escolher a modalidade que já está cadastrada, não consigo salvar, teria que salvar com outra modalidade voltar a editar para escolher a modalidade desejada. CORREÇÃO: O campo modalidade deve ser preenchido com a modalidade atual.
  CORRIGIDO 15-11-2026: o combo de modalidade só listava jogos sem modalidade cadastrada, então o
  jogo da própria modalidade sumia na edição. Agora a edição traz o jogo atual selecionado e
  travado (o jogo não muda na edição). Teste: `tests/integration/modalidade-form.test.php`.
