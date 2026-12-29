# Homologação de campo • Zooloo e app-zooloo

27/12/2026 · plano ativo para execução futura · executor Opus 5.6 · revisão independente Astra 6.3 em Medium. Rodada de ensaio R1 executada em 27/12/2026, **sem aprovação** (ver [Rodada R1](#rodada-r1--ensaio-de-27122026)).

## Controle e preparação

- Base de elaboração Zooloo e9e712bbb4aa295162ebff7474b87da5b917e3be e app e2ac41b92001bcc211c704e47759844cb56d19f3. Plano irmão obrigatório `../app-zooloo/docs/exec-plans/active/2026-12-27-homologacao-campo-zooloo-app.md` (caminhos entre repositórios relativos às raízes). Não confundir versão do código com versão instalada.
- **Registro AP-PLANO** — revisão estática dos dois documentos em 27/12/2026 sobre e9e712b e e2ac41b, 11 lacunas (disposição na Rodada R1), parecer Astra **desfavorável ao roteiro**, aprovador responsável ___, decisão pendente. O responsável mandou executar as dez etapas, por isso a rodada vale como ensaio. Antes da execução, Astra reconstrói lista de menus/rotas/métodos e catálogo, resolve IDs sem teste, recalcula massa e confirma autorização do escopo. Fixar revisão aprovada antes de rodar.
- Opus abre um manifesto por rodada com ID, data/hora e fuso do servidor (America/Sao_Paulo), git rev-parse HEAD e git status nos dois repos, build implantado, migrations, nome lógico do banco isolado, versão PHP/PG, APK e hash, dispositivos M01, periféricos, navegador/SO, ferramenta e versão, redes, URLs painel/API/checkout/retorno, perfis/grupos e permissões, flags, agenda e política de recuperação. Confirmar backups e responsável pela limpeza de dados sintéticos. Sem escrita em produção, infraestrutura, publicação, contato externo ou dinheiro real. Não alterar relógio, triggers, segredos nem dados por SQL. Localhost e /rest.php são referências de desenvolvimento, não endereço de release no Android.
- Conferir resultados de composer check e npm run check dos commits usados, catálogo REST e deploy. Automação só em teste. Conferir B99 (limpeza), B100 (circulares, migration → painel → catálogo/APK), B95 (início da coleta), B96/97 (Pix), B76/89/94 (campo), A40–48 e A72/73/76/77 nos dois tech-debt.md. Não executar migrations neste roteiro. Backend sem plano ativo anterior, consultar completed/2026-12-22-dt-{resultados,seguranca,pendencia,repeticao,regras}.md e planos citados no móvel.
- Rodada inicial isolada M01, S1–S3, C1–C3, J-M-2-33 em concurso separado, V1A, V3 pós-gravação, R1, F1–F4 pela jornada E1 e X0. Completa com massa nova, todos os IDs da etapa atual, variantes e dispositivos, inclusive inicial. Reteste em build corrigido com novos IDs reais, mesma massa lógica e regressão dos vizinhos. Nunca misturar lançamentos de rodadas ou casos na conta de E1.

**Impressão térmica adiada por solicitação do responsável.** M02, M03 e M04-T ficam em Não executado para uma rodada posterior com aceite próprio. Não exigem impressora, bobina ou foto de papel agora e não entram no denominador da aprovação atual. Manter POS e celular, comprovante digital, leitura de QR em outra tela, permissões e contadores de segunda via sem disparar impressão. M04 cobre a conferência digital.

## Convenção executável e ficha

P0 crítico, P1 demais. W = navegador com MCP Hero ou Playwright, registrar qual. T = ADB nos dois Android físicos C e P com procedimento M01–07, ações presenciais conforme etapa. A = observar REST /rest.php pelo contrato e logs autorizados (classe abreviada sem RestService), conferir HTTP, envelope status/data, campos e motivo. B = leitura autorizada do PostgreSQL por identificador da massa em transação READ ONLY, extrato mínimo antes/depois. W inclui conferir persistência após atualizar e log de ação quando existente. Tela só web usa requisição Adianti e persistência, sem inventar REST. T local sem chamada exige ausência de gravação. Falha antecipada de UX deve impedir envio, testar também pelo cliente de contrato autorizado a recusa de negócio (422 quando previsto), sem movimento.

Referências de cada linha por prefixo, em docs salvo indicação. S usa design-docs/permissoes.md, terminal-binding.md, app/service/rest/RestEndpoints.php e autenticação dos dois repos. C/J/R/E/F/V usam product-specs/dominio.md e references/api-contract.md no método citado, schema em generated/schema.sql e testes homônimos em tests/integration. J/V também usam no app product-specs/regras-jogo.md e fluxo-app.md. X usa ADR-003, pix.php, meio-pagamento-pix.test.php e AguardandoPix.tsx. M remete ao plano irmão.

Cada item enumerado, perfil, falha, faixa, aparelho e estado alternativo gera ficha própria com sufixo legível (ex. J-QUI-25-5/AP/4/C). Expandir antes da rodada, sem aprovação em bloco. Em todas as linhas herdar esta ficha e guardar por rodada/ID/tentativa em repositório restrito de evidências.

```text
ID/variante ___ prioridade ___ referência ___ rodada ___ executor/hora ___
perfil/área ___ equipamento/rede ___ ferramenta real ___ versão/manifesto ___
pré-condição/dados ___ passos e esperado herdados + valores congelados ___
correlação terminal / vendedor / chave / autorização / jb / sorteio / cobrança / pagamento / lançamento ___
observado W ___ T ___ papel (futuro) ___ A ___ B ___ justificativa se superfície ausente ___
arquivos sanitizados + SHA256 ___ status Não executado | defeito ___ | reteste ___
parecer Astra ___ evidência faltante ___ ação/responsável ___
```

Estados exclusivos **Não executado**, **Aprovado**, **Falhou**, **Bloqueado**. Dependência ausente na rodada gera Bloqueado com causa, impacto, responsável e condição de retomada. Ausência prevista se aprova apenas comprovando a restrição. Guardar capturas antes/depois, comprovantes digitais legíveis, resposta e log com horário e extrato B quando indicado. Pseudônimos constantes entre superfícies, mapa local restrito. Ocultar senhas, JWT, cookies, chaves, URLs de checkout, QR, serial, documentos, telefones, nomes reais, IPs e IDs sensíveis inclusive em imagens e metadados. Não versionar evidência bruta.

## Inventário e massa

Ativo significa implementado nesta base, sujeito a ACL e confirmação no alvo. Condicional depende de parâmetro, associação, hardware ou serviço. Pendente indica implantação sem comprovação. Desativado exige prova negativa. Opus compara menu*.xml, programas efetivamente liberados, ações de app/control, app móvel (incluindo abas e modais), RestEndpoints::MAPA e catálogo da instância com as linhas abaixo. Registrar diferenças com ID novo e oráculo aprovado antes de cobrir. Nunca extrapolar de teste para produção.

Usar contas fictícias M Master 1, A Administrador 6 sem vendedor, G Gerente 4 coletor ativo da área Norte N, H da Sul S, V1/V2 Vendedor 5 em N (pontos P1/P2), V3 em S (P3, usar terminal TS ou TP multiusuário se autorizado), U grupo 2, MA misto 6+4. Terminal TC exclusivo V1, TP compartilhado autorizado para V1/V2, TG coletor. Definir dia D hoje no servidor, três extrações JB E/F/K de 10 posições às 14/16/18h, limites cinco minutos antes (adaptar a horários futuros documentados), concursos separados por família, agenda diária, E+1 amanhã. Resultado Z = 1234,5678,9012,3456,7890,1111,2222,3333,4444,5555. Resultado negativo dez milhares distintas 9900 a 9909 (para 3L usar 8888 repetido somente se aceito ou escolher milhares sem pares apostados). Dinheiro, sem brinde, sem outras operações, comissão 10%, saldo inicial zero, flags de venda/cancelamento/reimpressão/pagamento liberadas salvo teste específico.

### Painel, cadastros e propagação

C1–C6 W A (M para sistema) + T V1/V3 + A/B. Para cada List/Form citado, criar registro CAMPO-D ou vínculo isolado, buscar e editar nome/valor, tentar duplicidade onde único e valor inválido, desligar/ligar quando oferecido e recarregar. Se singleton editar e restaurar valor prévio. Se exclusão disponível testar só registro descartável sem vínculo e conferir ausência real (B82). Confirmar cad_/cfg_/system_ correspondente, nova sessão e leitura no app, validar e registrar novamente com dados antigos para confirmar regra vigente. Sem consumidor móvel, comprovar ausência em MAPA. Um ID por tela.

|ID|Inventário ativo salvo indicação|Passos específicos e esperado|
|---|---|---|
|C1 P0|Area, Gerente, Vendedor, Usuario, Terminal|Criar N/S, G/H, P1–3, usuários e vínculos S1. Ponto é vendedor. Conferir gerente único por área, telefone fictício, início e saldo de coleta, Vendedor.me em Conta/perfil e rejeição de inativo. Transferir ponto descartável e conferir carteira antiga/nova.|
|C2 P0|Extracao, Modalidade, InstantaneaModalidade e {Lotinha,Quininha,Seninha}Extracao/Modalidade|Criar por família, ajustar dias, hora, grade, faixas e prêmios. Recusar grade impossível, sempre/nunca premiada e duplicadas. Conferir sete sorteios regulares nos dias corretos, Sorteio.datas/abertos e Modalidade.jogos/listar/disponiveis, home, calendário e J.|
|C3 P0|Parametros, ParametrosSistema (M), AreaExtracao, AreaLimite, AreaCotacao, PalpiteCotado, VendedorModComissao, ExtracaoDescarga|Variar família ligada/desligada, texto do pule CAMPO, janela e associação N/E, restrição cfg_extracao_modalidade vazia e só M se houver massa preparada. Comparar visibilidade, validar, registrar e comprovante digital. Executar JX, F5 e F6.|
|C4 P0|MeioPagamento condicional|Liberar e bloquear por banca, área e vendedor, reabrir tela B101. Pagamento.meios e preview coincidem, nenhum meio impede venda, registrar bloqueado recusa. Testar mínimo 1 com 0,99 e 1.|
|C5 P1|Circular pendente B100|Criar global, N e futura, editar, ativar/desativar e excluir rascunho. Login e retorno mostram pendentes vigentes em ordem, V3 sem N, coletor vazio. Circular.marcarLida duas vezes e outro aparelho, uma mov_circular_leitura. Editar antes de ler, versão velha recusada, reler. Falha não encerra sessão.|
|C6 P1|Administração SystemProgram/Group/Unit/Role/User, SystemPreference, painel inicial/dashboard e atalhos|M criar conjunto temporário sem privilégio financeiro, atribuir a U, conferir efeito e retirar. Preferência reversível. Ver S3.|
|W1 P1|Framework condicional por template/programa|W M/U conferir Welcome, CommonPage, PublicView, busca, perfil, contatos, 2FA se habilitado, registro e recuperação/renovação de senha só com caixa de teste. Wiki, posts, agenda, documentos/drive, mensagens e notificações, criar rascunho CAMPO, filtrar, ler e conferir privacidade, sem disparos. Registrar o que estiver oculto em menu público/basic/top/bottom.|
|W2 P1|SystemLogDashboard, AccessLog, ChangeLog, SqlLog, RequestLog, ScheduleLog, PHPErrorLog, SessionVars|W M filtrar por D e identificar login e edição de C1 nos logs aplicáveis, conferir vazio/indisponível nos demais e restrição S3. Ferramentas internas de informação, módulos, suporte, diff, tabelas, navegador de dados e painel SQL só inventariar permissão no dashboard, sem comandos ou exposição de conteúdo.|

### Sessões e revisão defensiva

|ID|Roteiro|Aceite e evidência|
|---|---|---|
|S1 P0 W A, T V1/V2, A/B|Login antes e após C1, serial da engrenagem ausente do cadastro, inativo, dono errado, exclusivo e multiusuário. Conferir Terminal.registrar autenticado com serial já vinculado e desconhecido.|Somente vínculos válidos, cad_terminal sem autocadastro. Pedido móvel desativado por decisão no plano cadastro-terminal. Inativar e conferir nova autenticação e refresh recusados.|
|S2 P0 T V1/V2 A/B|Senha errada e correta, validateToken, aguardar TTL de teste, refreshToken e duas leituras simultâneas, perder resposta na rotação A57, logout, logoutAll em dois aparelhos, trocarSenha em Conta e expirar refresh. Trocar operador com carrinho e pendência.|Par rotacionado, credencial revogada não autoriza operação, reautenticação quando necessária, troca de senha mantém novo par e encerra demais. Sem replay entre usuários, carrinho limpo e pendência só do dono. Confrontar B75/86/87 e log de sessão.|
|S3 P0 W todos, T V1/V3/G, A/B|Percorrer menus, sessão web expirada, sair e voltar. Repetir filtros, detalhes, exportações e ações de C/R/F com massa N/S e contas conhecidas. Consultar bilhete V1 como V2 e coleta como vendedor.|M tudo, A negócio e Usuários sem framework/Parâmetros Sistema, MA maior perfil, G só áreas próprias, jogos consulta, sem configuração, U início/perfil, vendedor sem negócio web. Sem leitura ou escrita indevida inclusive totais. REST independente, VendasJb e getToken fora da lista.|
|S4 P0 W operador de infraestrutura somente leitura|Por host de painel, API, APK e pix.php registrar DNS/resolução, zona e proxy efetivo na conta autorizada, horário e evento correlacionado à requisição normal. Inspecionar certificado, nome, validade, cadeia, HTTPS, modo até origem e restrição de acesso à origem por configuração.|Mapa host → camada comprovada → política → evidência. Cabeçalho isolado insuficiente. Sem proxy confirmado atribuir só ao componente demonstrado. Sem acesso, bloquear verificação correspondente. Não testar desvio da origem.|
|S5 P0 W M/G T V1/V3 A|Comparar respostas autenticadas sucessivas sob perfis distintos e após logout, política de cache, Age e eventos de borda. Acompanhar login, refresh, venda, status, retorno Pix e atualização nos registros WAF, rate limiting e Access com tráfego normal.|Sem cache compartilhado de dados privados, desafio HTML no JSON ou bloqueio de callback legítimo. Distinguir evento de borda de recusa da aplicação. Conferir política por rota, identidade e limites configurados, B72–77 e B93 por revisão de configuração/logs sem segredos. Ausência comprovada de controle registrar risco e responsável, bloquear validação específica.|

Skill cloudflare localizada e lida em `~/.codex/.tmp/plugins/plugins/cloudflare/skills/cloudflare/SKILL.md` e references/waf/README.md. Revalidar disponibilidade e documentação oficial na rodada para opções dependentes de versão. Se indisponível registrar em S4/S5 fonte faltante e impacto. Nenhuma zona, proxy ou proteção presumida. Mudança de infraestrutura requer autorização específica.

## Matriz de jogos

Leitura do catálogo local applications de 27/12, cruzada com teste (incompleto, inclusive IDs divergentes). Nenhuma venda nesses bancos nesta etapa. Repetir SELECT autorizado no alvo. ID = J-sigla-jogo-modalidade, X sem cadastro. Confirmar descrição e filtro_banca dos M homônimos, não associar por sigla apenas. Ativo local requer ainda flags, cadastro, área, parâmetros e extração. X indica pendência de cadastro a resolver pelo executor na homologação isolada. Não é justificativa para pular o teste. PS1/5 tem ramo SQL e regra móvel, ausente dos dois catálogos. BIL/Bilhetinho, PS e DDCOMB desativados, PalpiteJb e migration 2026-12-23_desativa_ps_ddcomb. Para esses três verificar ausência e recusa sem gravação. MB só via JB1.

```sql
SELECT j.jogo_id,j.abreviacao,j.ativo,j.filtro_banca,j.tamanho_max,j.qtd_colocacao_premio,j.informar_valores_modalidade,
 m.modalidade_id,m.apresentacao,m.ativo,m.multiplicador,m.qtd_dezenas_grade,
 m.multiplicador_colocacao_01,m.multiplicador_colocacao_02,m.multiplicador_colocacao_03
FROM int_jogo j LEFT JOIN cad_modalidade m USING(jogo_id) ORDER BY 1,7;
```

### J0 P0 • cadastro e ativação obrigatórios antes da venda

Opus executa por jogo ativo (int_jogo.ativo = S) e por modalidade da matriz, incluindo as descobertas no alvo. Usar W com A/M, T V1, A e B. Não alterar produção. Manter as restrições intencionais descritas acima. Se PS1/5 existir ativo no alvo, incluí-lo na rodada positiva.

1. Registrar estado inicial e IDs. Para cada jogo elegível sem cadastro criar CAMPO-sigla-jogo pelo formulário da família em C2. Se já cadastrado, reutilizar e ativar se necessário, sem duplicar. No JB o combo de novos exclui jogos já cadastrados. Cadastrar M/C/D antes dos compostos. Usar fator 10 para X apenas quando o campo for editável. Com informar_valores_modalidade=N deixar campos desabilitados vazios e usar os fatores das bases. Nos jogos Milhar Moto 01/02/03 (34/35/36), testar cada ID separadamente com multiplicador e campo de primeira colocação em 10, confirmar 1234 no primeiro por R$ 1 → R$ 10 e erro → zero.
2. Ativar cadastro, família, área e extração compatível, liberar horário, limites e cotação da massa. Salvar, reabrir, conferir ativo no banco, Modalidade.jogos/listar/disponiveis e seleção no app. Vincular ID original X ao modalidade_id gerado. Registrar também a configuração anterior para restauração autorizada após retestes.
3. Executar /OK, /N, /AP e /ZERO para cada linha. Exigir resultado efetivamente recebido e apurado, incluindo faixas, bilhete perdedor e reapuração R2 onde permitida. Registrar por linha o palpite, valor, fator, resultado lançado ou sorteado, posição, prêmio esperado, apurado, diferença em centavos e provas W/T/A/B. Cadastro ou venda isolados não aprovam a modalidade.
4. Abrir DEF-ID por problema, inclusive ausência no combo, falha ao salvar, ativação sem propagação, resultado não processado ou prêmio divergente. Anexar estado inicial/final, IDs, passos, mensagem e logs sanitizados. Marcar Falhou para defeito observado e Bloqueado nos dependentes impedidos, com causa. Prosseguir nas modalidades independentes. Exigir RT-ID com nova venda e apuração após a correção. Nenhuma linha elegível sem apuração pode ser aprovada.

**Cada linha vendável gera quatro casos P0** T V1, W A, A/B. Testes bilhete-modalidades, combos-modalidade-jb, dt-cartelas, bilhete-instantaneo e triggers func_trg_mv_jb_sorteio_atualiza_palpites e func_trg_mv_sorteio_{regular,qui_sen,lotinha}. Guardar ainda previsão e linhas expandidas antes do sorteio. Congelar valores esperados em centavos antes da execução com a configuração efetiva, revisar qualquer mudança de premissa. Nunca usar a própria resposta observada como único oráculo.

1. /OK abrir Home, família, modalidade, palpite da linha, primeiro prêmio (janela abaixo), R$ 1 por cada, adicionar, escolher E ou concurso correspondente, preview, Bilhete.validar sem gravação e registrar uma vez. Exigir uma mov_jb por chave, itens mov_jb_sorteio e palpites mov_jb_sort_palpite corretos, detalhe, tela, comprovante digital e ConsultaVendas com mesmo total.
2. /N retirar último dígito ou última dezena, grupo 26, dupla/terno sem última parte, duplicar palpite, exceder quantidade. Recusa sem bilhete ou cobrança. Partes iguais permitidas em 3L e GCOMB, testar também essa exceção.
3. /AP lançar resultado vencedor por R1 e conferir colocação, ganhou_premio_total, Premio.situacao e relatório. /ZERO vender para outro concurso, aplicar resultado perdedor, R$ 0 e sem pagamento. Para instantâneo seguir JI em vez de lançar. Para cartela repetir /AP por faixa incluindo zeradas.
4. Coluna fator indica retorno em reais de um acerto integral de R$ 1 sem ajuste, ou faixas 1/2/3, com regras especiais abaixo. Nos jogos sem cadastro usar massa dedicada. Se valor mínimo impedir o vetor, registrar adaptação e novo cálculo antes da venda.

|ID|Modalidade|Oferta|Palpite|Fator|
|---|---|---|---|---|
|J-BIL-1-X|BIL |desativado|123|—|
|J-C-4-34|C CENTENA|ativo local|234|500|
|J-CD-19-X|CD |cadastrar e ativar|234|10|
|J-CI-5-X|CI |cadastrar e ativar|432|10|
|J-CINST-38-41|CINST CENTENA INST|ativo local|234|600|
|J-D-8-35|D DEZENA|ativo local|34|50|
|J-DD-12-36|DD DUQUE DE DEZENA|ativo local|34x78|150|
|J-DD3L-23-X|DD3L |cadastrar e ativar|34x78|10|
|J-DD3La-31-X|DD3La |cadastrar e ativar|12x67|10|
|J-DD3Li-29-X|DD3Li |cadastrar e ativar|12x23|10|
|J-DDCOMB-15-X|DDCOMB |desativado|34x78|—|
|J-DG1_2-16-X|DG1/2 |cadastrar e ativar|09x20|10|
|J-DG1_5-11-39|DG1/5 DUQUE DE GRUPO 1/5|ativo local|09x20|15|
|J-DINST-39-42|DINST DEZENA INST|ativo local|34|60|
|J-G-6-38|G GRUPO|ativo local|09|15|
|J-GCOMB-7-X|GCOMB |cadastrar e ativar|03x09|10|
|J-GINST-40-43|GINST GRUPO INST|ativo local|09|18|
|J-LOT-37-25|LOT Lotinha 17|ativo local|01…17|5000/0/0|
|J-LOT-37-26|LOT Lotinha 18|ativo local|01…18|1000/0/0|
|J-LOT-37-27|LOT Lotinha 19|ativo local|01…19|250/0/0|
|J-LOT-37-28|LOT Lotinha 20|ativo local|01…20|80/0/0|
|J-LOT-37-29|LOT Lotinha 23|ativo local|01…23|2/0/0|
|J-LOT-37-30|LOT Lotinha 22|ativo local|01…22|8/0/0|
|J-LOT-37-31|LOT Lotinha 21|ativo local|01…21|20/0/0|
|J-M-36-X|Milhar Moto 03|cadastrar e ativar|1234|10|
|J-M-34-X|Milhar Moto 01|cadastrar e ativar|1234|10|
|J-M-35-X|Milhar Moto 02|cadastrar e ativar|1234|10|
|J-M-2-33|M MILHAR|ativo local|1234|4000|
|J-MB-20-44|MB MILHAR BRINDE|avulsa inativa|automática|0|
|J-MBP-28-3|MBP Milhar Brinde|ativo local|1234|100|
|J-MC-9-X|MC |cadastrar e ativar|1234|10|
|J-MCD-18-X|MCD |cadastrar e ativar|1234|10|
|J-MCI-10-X|MCI |cadastrar e ativar|4321|10|
|J-MI-3-X|MI |cadastrar e ativar|4321|10|
|J-MINST-22-40|MINST MILHAR INST|ativo local|1234|4000|
|J-PS-21-X|PS |desativado|09x20|—|
|J-PS1_2-26-X|PS1/2 |cadastrar e ativar|09x20|10|
|J-QUI-25-5|QUI Quininha 13|ativo local|01…13|4000/120/15|
|J-QUI-25-6|QUI Quininha 14|ativo local|01…14|3000/90/12.5|
|J-QUI-25-7|QUI Quininha 15|ativo local|01…15|2500/75/10|
|J-QUI-25-8|QUI Quininha 16|ativo local|01…16|2000/60/7.5|
|J-QUI-25-17|QUI Quininha 45|ativo local|01…45|12/0.36/0|
|J-QUI-25-18|QUI Quininha 35|ativo local|01…35|40/1.2/0|
|J-QUI-25-19|QUI Quininha 30|ativo local|01…30|90/2.7/0|
|J-QUI-25-20|QUI Quininha 25|ativo local|01…25|230/6.9/0|
|J-QUI-25-21|QUI Quininha 20|ativo local|01…20|700/21/0|
|J-QUI-25-22|QUI Quininha 19|ativo local|01…19|900/27/0|
|J-QUI-25-23|QUI Quininha 18|ativo local|01…18|1200/36/0|
|J-QUI-25-24|QUI Quininha 17|ativo local|01…17|1500/45/0|
|J-QUI-25-32|QUI Quininha 40|ativo local|01…40|22/0.66/0|
|J-SEN-27-1|SEN Seninha 18|ativo local|01…18|1300/39/0|
|J-SEN-27-2|SEN Seninha 19|ativo local|01…19|900/27/0|
|J-SEN-27-4|SEN Seninha 17|ativo local|01…17|1800/54/0|
|J-SEN-27-9|SEN Seninha 14|ativo local|01…14|6000/180/30|
|J-SEN-27-10|SEN Seninha 15|ativo local|01…15|4000/120/25|
|J-SEN-27-11|SEN Seninha 16|ativo local|01…16|2600/78/15|
|J-SEN-27-12|SEN Seninha 40|ativo local|01…40|8/0.25/0|
|J-SEN-27-13|SEN Seninha 35|ativo local|01…35|18/0.54/0|
|J-SEN-27-14|SEN Seninha 30|ativo local|01…30|48/1.45/0|
|J-SEN-27-15|SEN Seninha 25|ativo local|01…25|150/4.5/0|
|J-SEN-27-16|SEN Seninha 20|ativo local|01…20|650/19.5/0|
|J-TD-14-37|TD TERNO DE DEZENA|ativo local|34x78x12|1500|
|J-TD3L-24-X|TD3L |cadastrar e ativar|34x78x12|10|
|J-TD3La-32-X|TD3La |cadastrar e ativar|12x67x45|10|
|J-TD3Li-30-X|TD3Li |cadastrar e ativar|12x23x34|10|
|J-TG1_10-33-X|TG1/10 |cadastrar e ativar|09x20x03|10|
|J-TG1_3-17-X|TG1/3 |cadastrar e ativar|09x20x03|10|
|J-TG1_5-13-X|TG1/5 |cadastrar e ativar|09x20x03|10|
|J-PS1_5-X-X|PS1/5|condicional ausente|09x20|10|

- JB simples usa Z, final 34 grupo 09, 78 grupo 20, 12 grupo 03. Testar ainda 0000 → grupo 25. DG/PS/TG fixar 1 até sufixo, DD/TD e 3L sem i usam 1–5. Para janela fixa um acerto completo paga um fator (soma de posições dividida por qtd_colocacao_premio), sem multiplicar custo. Inverter 09x20 em PS1/2 perde, DG1/2 mantém. GCOMB usa grupos de 12 e 34. 3Li usa pares sobrepostos na mesma milhar, 3L usa mesmo índice em linhas distintas, 3La índices e linhas distintos. Para TD3La trocar terceiro número de Z por 9045. Usar complemento sem novas combinações (ex. 8800,8801,…), isolar uma combinação ganhadora por ensaio. GCOMB e 3Li permitem selecionar posição.
- Compostos com bases de desenvolvimento M/C/D a 4000/500/50. Para obter base exata R$ 1 substituir valor do caso por quantidade de linhas MC 2, CD 2, MCD 3, MI 24, CI 6, MCI 48 (24 arranjos de quatro e 24 de três). Conferir em Z primeiro prêmio respectivamente 4500, 550, 4550, 4000, 500, 4500. Repetir invertida 1111 com uma permutação e testar máximo 10 versus 11 dígitos. Confirmar presença das bases B88.
- Cartelas QUI/SEN/LOT de q marcadas, grade 80/80/25. Resultado 01…s (5/6/15). Para h acertos usar 01…h e completar q−h com  s+1 em diante. QUI/SEN testar h=s,s−1,s−2,s−3. LOT testar 15 e 14. Só melhor faixa, nulo/zero não paga, segunda zerada permite terceira em s−1. Ex. QUI13 paga 4000/120/15/0. Trocar multiplicador após venda, antiga conserva faixa, nova assume alteração, mudança de universo durante aposta aberta recusada. Testar grade+1, 00, repetida, surpresa e lote de três distintas. Cartela em E/F da família custa 2, sem rateio.
- JI P0 por INST. Sem escolher E, venda isolada, um sorteio imediato por item. Comparar milhares reais e finais por posição. Com 1234 em primeiro cada um dos quatro palpites ganha o fator da linha, com 8888 perde. Usar fixture determinística homologada se disponível ou amostra limitada previamente autorizada, marcar ramo não observado Bloqueado, sem forçar resultado ou saturar banca (B98). Testar janela N início incluso e fim excluído, área desligada, qtd_premios+1, cobertura total e mistura recusadas. Conferir tetos diário e por colocação por configuração e logs, sem aceitar prêmio acima da trava correspondente. Modos direto, C, A, reduzir animações, pular/voltar, sem nova revelação no detalhe, resultado incompleto sem falso prêmio. App não cancela, painel só M/A com motivo, sem prêmio e com dia aberto, conferir log, resultado somente leitura.
- JB1 P0 C3 M/A + V1. Milhar Premiada com mínimo 10 e prêmio 100, vender 9,99/10/11 em duas extrações. Primeiro sem MB, demais com uma MB na primeira cronológica, valor e comissão zero, lançar milhar gerada em primeiro paga 100, só em segundo paga 0. Verificar avulsa recusada e ausência em cartela/instantâneo. MBP separada, multiplicador 100 vezes parte inteira do bilhete limitada a 10, conferir 1 e 11 → 100 e 1000 se ofertada.
- JX P0 V1/A T W A/B. M 1234 e 9876 do 1º ao 5º, R$ 1 por palpite, por cada total 10, rateado 2 e base 0,20, só primeiro acerta 4000 ou 800. Repetir 10º isolado e acima do máximo. Dividir 10 entre E/F/K → 3,34/3,33/3,33 contra 30 sem rateio. Mínimo por prêmio 1, rateado em cinco 4,99 recusa e 5 passa. Mínimo item 2, limite digitado 10 e vendedor 20, conferir igualdade e centavo externo isoladamente. Cotação 0 bloqueia inclusive componente e surpresa, 50% avisa e reduz M de 4000 para 2000, 150% → 6000. Conferir B90 com 0,02 dividido em dez, registrar base zero como risco de prêmio.

## Venda, apuração e financeiro

Casos abaixo W A/G, T V1 (G para coleta), A/B salvo substituições explícitas. Usar M 1234 a R$ 1 em E e Z salvo indicação. Conferir unicidade por vendedor e chave, além da contagem por intenção de venda e autorização para detectar duplo toque com chaves diferentes. Comparar soma dos itens e total sem multiplicar bilhete por junções. Para pagamento conferir itens, pago_em, pago_usuario_id, sorteado_valor_pago e recibo. Para o caixa cruzar com mov_fechamento_dia e mov_caixa_lancamentos. Consultas parametrizadas pelo operador no ambiente isolado, por exemplo

```sql
SELECT jb_id,total_bilhete,comissao_valor,cancelado,reimpressao,meio_pagamento
FROM mov_jb WHERE vendedor_id=:v AND chave_idempotencia=:k;
SELECT jb_sorteio_id,sorteio_id,total_sorteio,valor_palpites,comissao_sorteio,
       sorteado_pago,sorteado_valor_pago,pago_em
FROM mov_jb_sorteio WHERE jb_id=:b;
SELECT jb_sorteio_id,palpite,premio_colocacao_01,ganhou_premio_total
FROM mov_jb_sort_palpite WHERE jb_id=:b;
```

|ID|Passos e entradas|Aceite específico e rastros|
|---|---|---|
|V1A P0|Home, atalhos, modalidade, digitar/apagar, surpresinha, marcar intervalos 1 e 5, resetar, adicionar/remover, trocar família recusando e aceitando limpeza, carrinho vazio, 150 e 151 itens. Preview E hoje e E+1, fechar venda J/OK.|Reset limpa intervalos e valor, 151º barrado, datas próprias, estimativa substituída pelo oficial. Validar sem efeito, após corte ou alteração de parâmetros entre tela e envio registrar recusa, sem venda parcial.|
|V2 P0|Bilhetes, lista todos/ativos/cancelados/premiados por período e páginas, detalhe, ler QR em outra tela [presencial], negar câmera e digitar Aut, tentar inválido e V2. Solicitar segunda via digital do original e prêmio pago/não pago, com e sem permissão, limite 1 e prazo vencido.|Bilhete.lista/detalhe/porAutorizacao só próprios. detalhe reimprimir=1 incrementa contador uma vez por autorização permitida, sem alterar venda. B92 usar contas preparadas se flags ausentes no painel. M04.|
|V3 P0|Wi-Fi e dados móveis. Interromper antes do envio e, em ensaio separado, após commit antes de receber resposta com bancada de falhas autorizada. Confirmar fase em logs e B, reiniciar, trocar usuário, voltar ao dono. Consultar porChave, Reenviar com mesma chave ou resolverPendencia em réplicas distintas.|Antes, zero até reenvio bem-sucedido, ou descartada em mov_jb_descarte com envio tardio 422. Depois, confirmada e mesmo pule sem duplicar. Pendência por banca/vendedor, vendedor_esperado divergente não grava. Sem prova da janela bloquear variante. A58 testar aviso legado somente em fixture.|
|V4 P0|Duplo toque e reinício durante envio. TC e TP V1 simultâneos por contagem regressiva, duas intenções de 1 e 2. Reenvio da mesma chave pelo cliente autorizado. Repetir corrida com fechamento e lançamento R1.|Um bilhete por intenção, total 3 para intenções distintas, mesma chave mesmo ID. Venda anterior incluída no retrato/apuração ou recusada sem gravação. Guardar linha temporal dos dois terminais e concorrencia-travas.|
|V5 P0|Cancelar antes do corte com motivo CAMPO, tentar de novo, sem permissão, motivo curto, vencido, pago, encerrado e com uma vaga diária concorrente. Repetir pelo pule e detalhe, inclusive cancelado, composto, rateado, cartela e extração indisponível.|Bilhete.cancelar uma baixa válida, cota nunca excedida. Bilhete.repetir restaura aposta original e valores com avisos de incompatibilidade, recalcula disponibilidade no preview. Somente confirmar gera nova chave e bilhete.|
|R1 P0|Resultado e {Lotinha,Quininha,Seninha}Resultado. Tentar antes da hora, incompleto e dezena repetida. Na hora lançar vetor J, consultar, limpar, relançar e encerrar. Conferir venda e pagamento em cada fase.|Inválidos sem gravação. Com números sai de abertos, limpeza zera acertos e só reoferta dentro do prazo. Antes de encerrar AGUARDANDO ENCERRAMENTO. Depois conferir Resultado.recentes, Apuracao, Premiacao, detalhe e system_change_log por sorteio.|
|R2 P0|Sorteio encerrado sem pagamento, G e depois A sem motivo e com motivo CAMPO. Trocar vencedor por perdedor e restaurar. Pagar e tentar nova correção.|Só M/A com motivo, continua encerrado, reapura de 4000 para zero e volta, sem resíduos, versão antiga recusada quando prêmio muda. Após pagamento números travados, log antes/depois.|
|F1 P0|Premio.situacao e pagar com versão e chave, reconsultar e reenviar, dupla confirmação app/painel Premiacao, tentar chave nova, versão ausente/antiga, vencido (prazo configurado +1), sem pode_pagar, perdido, cancelado e outro vendedor.|Um recibo original e uma saída. Reenvio idempotente, recusa sem débito adicional. V2 não paga V1 pelo app. Em réplica pagar pelo painel A sem vendedor, saída BANCA sem reduzir caixa do ponto. Conferir comprovante e segunda via.|
|F2 P0|G Coleta, saldos, lançamento individual, lote P1/P2, histórico e recibos. Reenviar chave, alterar valor, excluir próprio hoje, repetir chave excluída. Tentar H, dia passado, inativo com saldo e sem movimento/saldo.|Coleta.saldos/lancar/lancamentos/excluir. Mesma chave mesmo recibo, conflito recusado, exclusão autorizada estorna e consome chave. Inativo visível com saldo ou lançamento no dia. Em réplica saldo inicial −5 hoje, pagamento C 5 zera, coleta D reduz. Antes do início não soma. ColetaList só leitura.|
|F3 P0|Fechamento do dia, situacao/fechar por V1, repetir, abrir segunda via digital, tentar venda, cancelamento, pagamento e data de ontem. G tenta reabrir, A em Vendedor reabre hoje com motivo CAMPO, atualizar app, vender mais 1 e fechar.|Retrato original imutável na repetição, ja_fechado, recusas com dia fechado, comissão conforme permissão atual, aviso de reabertura B94. Novo retrato +1 em dinheiro e +0,10 comissão. Sem reabertura REST. Dia seguinte aberto.|
|F4 P0|Caixa.resumo e app caixa, movimento, comissão, fechamento e resultados. Hoje, 7/30 dias, calendário, 93 e 94 dias. W ConsultaVendas, VendasPorSorteio, Apuracao, MapaApostas, Bilhete, MovimentoExtracao, GeralCaixaJb, GeralFinanceiro, GeralComissao, MovimentoVendasModalidade/Vendedor/Extracao e Coleta.|Por tela filtrar N/S, ponto, extração e D onde oferecido, abrir detalhe, limpar, conferir vazio, estatísticas, exportação disponível e totais além da primeira página com 11 vendas de 1. Conferir E1 e M04. 94 recusado, comissão oculta null, prêmio por data de venda versus pagamento D+1, BANCA separada.|
|F5 P0|C3 vender D de 10 com comissões concorrentes 1/2/3/4/5/10% na ordem área, área+modalidade, modalidade, área+vendedor, tripla, vendedor base. Remover vencedora em etapas. Cotação D geral 20 e específica 30.|Comissão 0,10/0,20/0,30/0,40/0,50/1. Geral vence, 34 em primeiro paga 200 e nova venda após retirar geral paga 300. Conferir triggers e F4.|
|F6 P0|ExtracaoDescarga e Descarrego. Configurar limiar de 5 para palpite, vender 7 no primeiro e 7 no segundo separadamente, cancelar outra de 1. Ver pendente detalhado e agrupado, PDF, Processar um, grupo ou Todas em réplicas.|Apostado ativo 7 por posição. Conferir excesso de 2 quando limite monetário direto. Só posição processada sai, grupo abrange ambas, Todas zera, histórico data_jb_sort_palpite sem cancelado ou soma duplicada, usuário/hora, encerrado sem processar ou PDF. Validar critério da configuração com descarrego.test.php antes de fixar excesso.|

### E1 P0 • jornada única de referência

W A cadastra C1–3, M01 vincula TC a V1, TP a V2 no ensaio, G em TG. V3 usa TS ou TP compartilhado em sessão separada. Anotar uma só cadeia D/N/P1/V1/TC/E/B01/K01/Aut01/Sorteio01/Pag01/L01/Fecho01 (aliases substituídos na ficha, nunca reutilizar chaves). T V1 vende D 34 primeiro por 1 com cotação 20, exibe B01, lê QR e consulta o caso V2 com a conta V1. Vende D 88 por 99 e D 77 por 10, cancela esta última. V2 vende 88 por 40 e V3 por 30 em S, todos primeiro prêmio. Limites preparados para aceitar 99. A lança Z e encerra. Só B01 ganha 20. V1 paga Pag01, guarda o recibo digital e G coleta L01 de 60 e L02 de 36 em P2. H consulta S. Fechar antes da variante de reabertura. Juntar F4 e extratos A/B à mesma cadeia. Rodar réplica com A pagador distinto e G coletor, BANCA paga 20, caixa P1 100 e residual P1 30.

|Ponto/vendedor/área|Bruto|Cancelado|Líquido dinheiro|Comissão|Pago pelo ponto|Caixa|A recolher antes|Coleta|Residual|
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|
|P1 V1 N|110|10|100|10|20|80|70|60|10|
|P2 V2 N|40|0|40|4|0|40|36|36|0|
|N|150|10|140|14|20|120|106|96|10|
|P3 V3 S = S|30|0|30|3|0|30|27|0|27|
|Total|180|10|170|17|20|150|133|96|37|

Caixa = líquido − Pix ativo − prêmios pagos pelo operador. Coleta acumulada = saldo inicial + caixa − comissão − coletas + pagamentos ao ponto. Não descontar coleta no retrato do caixa. Recalcular em centavos a partir dos movimentos, incluindo o período efetivo de coleta. Geral Financeiro mede resultado da banca, separar da dívida do ponto.

## Pix InfinitePay • condicional, bloqueado por padrão na banca

X0–X5 P0. W A/M por Hero ou Playwright, T V1 C/P e L presencial, A Pagamento.meios/status e Bilhete, B mov_pix_cobranca, mov_jb e caixa, operador autorizado no provedor. Anexar cronologia pseudonimizada por chave, ID da cobrança, evento, confirmação e bilhete, sem capturar conteúdo pagável.

|ID|Roteiro e aceite|
|---|---|
|X0|Em https://admin.alwaysdata.com/ consultar em leitura conta, site, domínio, diretório/release, logs, banco e ambiente de integração. https://zooloo.alwaysdata.net/ é só candidato. Confirmar com responsável e provedor versão publicada, titular fictício, conta de teste, banco isolado, HTTPS, S4/S5, retorno GET e webhook POST /pix.php e suporte real à simulação. Sem acesso, homologação isolada ou confirmação simulada, bloquear casos dependentes antes de gerar link. Não pressupor sandbox InfinitePay. Qualquer dinheiro real ou estorno real exige autorização específica separada.|
|X1|C4 e M07. Venda D 34 de 1 PIX, chave única. Aguardando_pagamento, uma cobrança aguardando por 300 s, zero bilhetes. Reenviar mesma chave, mesmo link. Abrir checkout, escolher Pix, [presencial] verificar eventual desafio WhatsApp apenas com canal de teste, ler QR em L ou copia e cola se oferecido, conferir valor e beneficiário simulado. QR vem do checkout, não é Aut do pule. Fechar e Continuar no app. Fechamento 422 enquanto vigente ou confirmando.|
|X2|Confirmar pelo simulador oficial, observar retorno, webhook, payment_check e status até paga, incluindo confirmando se observável em log. Repetir notificação pelo provedor e retorno em ambas as ordens, reconsultar após perda de rede. Uma emissão, um recibo, reenvio mesmo bilhete, Cobranças Pix e app coincidem. Sem outras operações, líquido 1, Pix 1, dinheiro 0, comissão 0,10, caixa 0 e coleta −0,10.|
|X3|Deixar vencer sem pagar, conferir expirada e zero emissão. Em outras cobranças simular confirmação tardia antes do corte (paga uma vez) e depois do corte (estorno, sem bilhete válido). Desistir por resolverPendencia e confirmar tardiamente, cancelada → estorno.|
|X4|Simular valor menor, meio incompatível e cancelamento de bilhete já pago. Conferir Pago — estornar, sem venda ativa. Só após comprovante simulado de devolução externa M/A marca estorno em CobrancaPix, G sem acesso. Não atribuir devolução ao vendedor. Conciliar por cobrança valores autorizados, emitidos, cancelados e devolvidos no provedor, painel, app e F4.|
|X5|Usar cenários de simulador para confirmação ausente, falha técnica e reentrega. Conferir webhook 400 não confirmado, 500 técnico e 200 aceito. Sem callback nem retorno, B97 exige conciliação manual do extrato contra aguardando/expirada. Abrir incidente se pago sem emissão, impedir nova cobrança até resolver. Não fabricar confirmação nem alterar banco.|

## Revisão, defeitos e decisão

Opus preserva tentativa original, agrega contagem por superfície, prioridade, modalidade e estado, lista desvios de catálogo, pré-condições e arquivos faltantes. Para cada defeito registrar DEF-ID, severidade, ID e variante, versão, aparelho, passos mínimos, esperado/observado, impacto financeiro ou de acesso, evidências, responsável, causa, correção/commit, build implantado e casos afetados. Reteste RT-ID referencia DEF-ID e tentativa, repete antes/depois no hardware e rede originais, inclui operador vizinho e regressão de caixa, duplica em C/P se aplicável. Reabrir se reincidir. Não sobrescrever tentativas.

Astra 6.3 em Medium revisa independentemente, sem homologar por relato de Opus. Registrar REV-ID, data, revisor, hashes, amostra e divergências por etapa.

1. Reconciliar programas e ações, rotas, MAPA, flags, migrations e SELECT com as fichas. Cada item precisa de execução ou indisponibilidade demonstrada. Distinguir lacuna do produto, ambiente e falha. Conferir diferenças B100, coleta já implementada no app apesar da tabela REST, emissão sempre completa de instantâneo B89 e ausência de PS1/5 local.
2. Rever todas as evidências P0 e defeitos, cruzar horários e aliases de ponta a ponta, recalcular em centavos cada faixa, rateio, prêmio, pagamento, coleta e retrato E1 com extratos independentes. Conferir falta de duplicação também após reinício. Verificar nos P1 ao menos uma ficha por tela e todas as exceções.
3. Revisar S e X com atribuição de camada comprovada, ocultação dos dados, conciliação do provedor e callbacks. Sem captura legível, fase de corte comprovada, build identificado ou prova de persistência, pedir evidência adicional ou reteste físico, manter caso sem aprovação. Conferir correção, escopo e evidências de cada RT antes de aceitar fechamento.
4. **Bloqueadores** incluem divergência financeira, prêmio incorreto, venda ou pagamento duplicado, perda de venda e quebra de isolamento por perfil ou área. Interromper fluxo afetado, preservar dados e impedir liberação. Exigir todos os P0 da etapa atual executados e aprovados, inclusive retestes físicos aplicáveis, zero bloqueador, cobertura completa reconciliada e parecer independente favorável. P1 pendente exige risco e decisão explícita do responsável. Pix bloqueado não recebe aprovação por analogia com dinheiro.

**Registro AP-HOMOLOGAÇÃO** — rodada ___, referência AP-PLANO ___, versões ___, contagens e pendências ___, DEF/RT ___, revisões REV ___, parecer Astra ___, decisão e escopo ___, responsável/data ___, pendente. Aprovar o roteiro não libera o produto. Só após conclusão efetiva atualizar dívida e mover planos para completed conforme AGENTS de cada repo.

Log de 27/12/2026 — elaboração documental e inventário local. Acessos de campo, implantação, dispositivos, revisão formal e decisões pendentes.

Log de 27/12/2026 — rodada R1 de ensaio executada; doze defeitos abertos (três P0, dois deles bloqueadores), nenhuma aprovação.

## Rodada R1 • ensaio de 27/12/2026

**Resultado: não aprovada.** Há dois bloqueadores (DEF-001, acesso, e DEF-009, prêmio) e um defeito crítico de segurança (DEF-006), o POS não estava conectado e o APK release não foi testado. Nas contas da E1 e da matriz J não houve divergência de prêmio, comissão, caixa ou coleta. A exceção é a aposta rateada cuja base arredonda para zero (DEF-009): dois bilhetes foram sorteados e não pagaram, um deles de R$ 1,00. Nenhum código foi alterado: o responsável pediu só o registro dos defeitos.

### Manifesto

- Executor Opus 5.6, 27/12/2026 entre 15:00 e 17:05 (America/Sao_Paulo). Zooloo e9e712b, app e2ac41b, PHP 8.2.32, PostgreSQL 15.18, Playwright no painel e ADB no aparelho.
- Banco `homologacao`, cópia de `applications`, atendido por um container próprio só em localhost, com Pix sem credenciais. `applications` ficou intacto (40 bilhetes, nenhum cadastro CAMPO).
- Aparelho C: Galaxy A71, Android 13, APK **debug** de 26/12 com o JavaScript atual. POS (P) ausente. Bluetooth desligado: nada foi impresso.
- Gates: `composer check` e `npm run check` passaram. O segundo falhou na primeira vez por catálogo REST defasado (B100); `npm run rest:exportar` atualizou `docs/generated/rest-catalogo.json` no app.
- APK SHA-256: debug `16db7d77…`, release `2e1d9084…` (não instalado).
- Evidência bruta fora do Git, em pasta local restrita do executor, com SHA-256 por arquivo: capturas, log do proxy, scripts e extratos do banco (bilhetes, itens com prêmio esperado e apurado, sorteios, permissões).
- **Lacuna do registro:** não foram abertas fichas individuais por variante nem extratos antes/depois de cada passo. Parte das respostas HTTP e das telas do painel só foi conferida na hora, sem arquivo. Por isso nenhum caso pode ser aprovado com base na R1.

Decisões do responsável: senhas de Master e Administrador trocadas por SQL só na cópia; APK debug como ensaio; POS Bloqueado; defeitos só documentados.

### Leitura do índice

O pai só recebe Aprovado com todos os ramos provados, e nenhum chegou lá. **Bloqueado** = falta algo externo. **Não executado** = o ensaio descrito passou, mas restam ramos. **Falhou** = há defeito aberto no próprio caso. A maioria das vendas da matriz J saiu por REST; no aparelho foram feitas Dezena, Quininha, Seninha, Lotinha e instantânea.

### Defeitos

|DEF|Sev.|Caso|Passos e observado|Esperado|Causa|
|---|---|---|---|---|---|
|DEF-001|**P0 bloqueador**|S3|Entrar no painel com um usuário do perfil Vendedor e abrir `VendedorList`. Lista os pontos de todas as áreas; o formulário gravou o limite de um ponto de outra área (100000 → 100001) e também traz login, senha e comissão. Nada entrou em `system_change_log`|Vendedor sem telas de negócio (`permissoes.md`)|`system_group_program` liga o grupo 5 a `VendedorList` e `VendedorForm`, também em `applications` e `teste`; `EscopoAcesso` só restringe o gerente. O servidor publicado não foi consultado|
|DEF-002|P1|C2|Salvar extração com Prêmio Máximo 11: aceita|Recusar acima de 10|`ExtracaoForm::onSave` não executa a validação no servidor|
|DEF-003|P1|C3|Abrir `AreaCotacaoList` com cotação sem extração: "Tentativa de acesso à uma propriedade não existente"|Coluna vazia|Leitura de `extracao->descricao` sem extração|
|DEF-004|P1|C1|Criar duas áreas com a mesma descrição: aceita, e os combos ficam indistinguíveis|Recusar ou diferenciar (decisão do negócio)|Sem unicidade|
|DEF-005|P1|JX, F5|Milhar com palpite cotado a 50%: a previsão mostra 4000 e o prêmio da linha é 2000|Previsão igual ao prêmio possível|`previsao_premio` ignora o palpite cotado|
|DEF-006|**P0**|S2|Errar a senha sete vezes: nenhuma recusa por excesso. Com `tmp/ratelimit` gravável, a sexta responde 429|Bloqueio após cinco erros|`AuthRateLimiter` grava com `@file_put_contents`; sem permissão para o usuário do Apache, falha calado e libera. Ocorre no container de desenvolvimento; conferir no publicado|
|DEF-007|P1|F6|Gerar o PDF do descarrego: abre vazio e sem mensagem. Com `app/output` gravável, o PDF sai certo|PDF ou erro claro|Mesma falta de permissão, sem checar o retorno da gravação|
|DEF-008|P1|W2|Abrir `SystemAccessLogList` como Master: "Campo sessionid não existe ou contém valor NULL"|Lista sem erro|As ações da linha usam `{sessionid}`, que aceita NULL no banco|
|DEF-009|**P0 bloqueador**|JX|Milhar 5555, R$ 0,02 dividido do 1º ao 10º: vendido com base 0,00 e previsão de 4000. Saiu no 10º, ficou como sorteado e o prêmio foi 0,00. O mesmo ocorreu com Centena Invertida de dez dígitos, **R$ 1,00** rateado em 264 combinações, previsão de 500|Recusar a venda ou pagar o proporcional|É o B90, com alcance maior: o valor rateado por combinação abaixo de meio centavo arredonda para zero em `valor_palpites`, e só o rateio entre extrações recusa. A regra é decisão do negócio|
|DEF-010|P1|JX|Por REST, vender TG1/3 do 4º ao 6º: aceito. A trigger só paga três posições seguidas dentro de 1–5 ou 6–10. DG1/5 do 1º ao 2º também foi aceito, e premiado|Recusar janela fora da modalidade|`validarColocacaoDaExtracao` só confere o limite da extração. O app fixa a janela, então depende de outro cliente|
|DEF-011|P1|S2|`logout` só com o Bearer responde sucesso e o token continua valendo|Revogar o access em uso (`api-contract.md`)|`logout` só lê `token` e `refresh_token` do corpo. O app envia os dois|
|DEF-012|P1|C4|`validar` com meio de pagamento bloqueado responde válido; `registrar` recusa|Mesmas regras nos dois (`api-contract.md`)|`validar` não confere o meio|

O B101 (bloqueio de meio de pagamento não aparece logo após salvar) foi reproduzido no painel. O B90 (0,02 em dez posições grava base zero) também, e virou o DEF-009.

### Observações sem defeito aberto

- O REST aceita 151 itens; o limite de 150 é só do app.
- Resultados no app mostra ao vendedor da área N os instantâneos vendidos na área J, antes dos concursos regulares. A consulta filtra pela extração, que é a mesma nas duas áreas.
- O comprovante mostrou sempre "Terminal: POS-MOBILE", texto que o app usa quando falta `terminal_id` na resposta. O painel põe `PHPSESSID_template` na URL.
- Lançar coleta não pede confirmação. Pagamento e fechamento tentam imprimir sozinhos.

### Ajustes de roteiro (AP-PLANO)

- Compostos pagam 4500/550/4550/4000/500/4500, não o fator 10 da matriz.
- Resultado entra já na hora-limite, porque a trigger iguala `hora_sorteio` a ela. Limpar não reabre a venda.
- MB avulsa é recusada pelo cadastro inativo, não pelo validador.
- Cotação de palpite aceita até 100%; a prova de 150% não se aplica.
- Horários usados: E 16:30, F 16:32, K 16:34 e uma extração extra às 17:00.
- Sem ID próprio: `SystemConcurrentAccessView`, `SystemPermissionController`, `EmptyPage`, `SystemDatabaseExplorer`. `menu-basic.xml` cita `WelcomeDashboardView`, que não existe.
- Falta definir o denominador de aprovação com Pix e ramos sorteados fora do controle.

### Revisão independente

**REV-1**, 27/12/2026, Astra 6.3 Medium, somente leitura. Parecer desfavorável à liberação e, na primeira leitura, também à fidelidade do registro. Foram aceitos: DEF-009 a 012, C1/F5/JX como Falhou, só P0 e P1 como severidade, os dois retratos de F4, o alcance do M05 e a lacuna de fichas. Não foram aceitos: DEF-002 e DEF-010 como P0 (o primeiro exige erro de um administrador; o segundo, um cliente que não é o app) e a ressalva sobre os instantâneos de outra área, confirmada no banco. O DEF-011 ficou P1 porque o app envia os tokens e sai de fato.

**REV-2**, mesma data e revisor: fidelidade favorável com ressalvas, liberação desfavorável. Achou o bilhete de R$ 1,00 do DEF-009 e a variante DG1/5 do DEF-010, ambos confirmados no banco e incluídos. O revisor **mantém DEF-010 e DEF-011 como P0**; o responsável decide.

**REV-3**, mesma data e revisor: apontamentos resolvidos, fidelidade favorável com uma ressalva de contagem de P0, já corrigida. Liberação desfavorável.

### Pendências para a próxima rodada

1. Corrigir DEF-001 e DEF-006, conferir os dois no servidor publicado e decidir a regra do DEF-009.
2. Conectar o POS e fornecer APK release assinado para o ambiente de teste.
3. Fechar os ramos marcados como faltantes no índice e retestar cada DEF.
4. Pix (X0–X5) e infraestrutura (S4, S5) dependem de acesso.

## Rodada R2 • correções de 27/12/2026

O responsável autorizou as correções e decidiu: DEF-009 avisa o vendedor e não vende; DEF-004 proíbe nome repetido; por enquanto o único aparelho é o A71; o alwaysdata é o ambiente de homologação em HTTPS. O código está sem commit; foi publicado no alwaysdata em 27/12 (ver "Publicação"). O índice abaixo continua com os resultados da R1 até o reteste completo de cada caso.

|ID|Correção|Reteste|
|---|---|---|
|DEF-001|Migration tira as telas do grupo 5 e `EscopoAcesso::telaLiberada` recusa no servidor|Teste e painel local: quatro telas negadas ao Vendedor|
|DEF-002|`Extracao::onBeforeStore` exige 1 a 10 no Jogo do Bicho; cadastro antigo fora da faixa só pode ser desativado|Teste e painel local|
|DEF-003|Coluna usa `extracao_descricao`, vazia vira TODAS|Teste e painel local|
|DEF-004|`Area::onBeforeStore` recusa nome repetido, com trava|Teste e painel local. Áreas já duplicadas continuam editáveis sem mudar o nome|
|DEF-005|Trigger regrava a previsão com a cotação aplicada|Teste compara com a apuração; REST local: 2000,00 nos dois|
|DEF-006|Pasta reserva, contagem com trava e 503 se não houver onde contar|Teste e HTTP local sem escrita em `tmp`: a sexta tentativa responde 429|
|DEF-007|Gravação do PDF conferida; falha mostra mensagem|Só teste automatizado|
|DEF-008|Sessão vazia não quebra a lista|Teste e painel local|
|DEF-009|Base zero recusada em `validar` e `registrar`|Teste, REST local e **A71**: item marcado, aviso "Aumente o valor", nada gravado|
|DEF-010|`PalpiteJb::validarJanela`|Teste e REST local|
|DEF-011|`logout` revoga o access do Bearer; falha não responde sucesso|Teste e REST local: 401 depois do logout|
|DEF-012|`validar` confere o meio; sem o campo, basta um liberado|Só teste automatizado|
|B101|Grade recarregada depois de salvar|Teste e painel local|

**alwaysdata, só leitura (X0 parcial):** um site PHP com HTTPS forçado, um banco, `pix.php` publicado e nenhuma tarefa agendada (falta a do `CobrancaPix::reprocessar`). O painel do provedor mostra só três variáveis de ambiente, nenhuma da InfinitePay; o arquivo de ambiente do servidor não foi lido. A versão publicada não foi identificada. X1 a X5 seguem bloqueados: dependem de publicar esta versão, configurar o Pix e definir se haverá simulador ou dinheiro real.

**Publicação (27/12, autorizada pelo responsável):** backup do banco e dos arquivos em `~/backup-20261227` no servidor. O publicado era `b6383e1`. Ordem: `circulares`, código, `vendedor_sem_painel`, `previsao_palpite_cotado`, `retira_estruturas_sem_uso`, ensaiadas antes em transação desfeita. `app/config` e `app/database` não foram tocados. Depois: login do painel e `pix.php` respondem 200, `.env` 404, grupo 5 sem telas, funções do banco iguais às locais e as 15 vendas preservadas.

**Reteste no alwaysdata (27/12, contas `hml_master` e `hml_vendedor`):** OK no painel DEF-001, 002, 003, 004, 007 (PDF gerado), 008 e B101; OK na API DEF-005 (M 2222 cotada a 50%: previsão 2000), 006 (sexta falha: 429), 009 (`validar` e `registrar`), 011 e 012, além de venda e cancelamento em dinheiro (bilhetes 16 e 17, cancelados). `hml_master` foi criada por SQL, com autorização; o resto, pelo painel. A extração 10 "HML TESTE" e a cotação da milhar 2222 foram desativadas no fim. **Não testado lá:** app no A71 (login recusado: "Terminal vinculado a outro vendedor"), DEF-010 (modalidades não cadastradas) e Pix.

**Pix (27/12):** no alwaysdata, quatro avisos falsos ou malformados ao `pix.php` receberam 400 e o retorno por GET ficou "em verificação", sem criar cobrança. Localmente, os 20 testes do Pix com provedor simulado passaram. X1 a X5 seguem bloqueados: faltam o handle da InfinitePay, as variáveis, a tarefa agendada e a autorização para pagamento real.

**Revisão independente:** três rodadas com o Astra, as três com parecer desfavorável. Os apontamentos confirmados foram corrigidos, inclusive os da última, que não teve nova revisão por ser o limite do roteiro. Dois não foram seguidos: índice único de área (a trava em `Area::onBeforeStore` cobre todas as gravações do painel) e recusar contador de login vazio (o arquivo nasce vazio antes da trava; recusar bloquearia logins simultâneos legítimos).

**Observação nova:** o limite de tentativas só existe no login do app. O login do painel (`LoginForm`) não passa por `AuthRateLimiter` (B106).

**Base da R3 (29/12):** a próxima rodada parte da identidade visual nova. No alwaysdata estão o painel do merge `b4b5b41` e o APK 7
(SHA-256 `13336c49a2552887ff76b46b5fa62c7ddc317cfde3a209791e01dc4b01e26d58`). Capturas e textos de tela da R1 e da R2 não servem mais de
comparação. Quem tem o APK 4 ou 6 precisa desinstalar antes do 7, porque a chave de assinatura é outra.

## Índice inicial das fichas

Cada linha é o ponto de partida para Opus. Duplicar com sufixos por variante e tentativa conforme a convenção, sem perder o histórico. Não concluir o ID pai enquanto houver ramo obrigatório sem prova.

|ID|Status|Observado|Evidências|Defeito|Reteste|
|---|---|---|---|---|---|
|C1|Falhou|Ensaio OK: áreas, gerentes, pontos, terminais e usuários criados pelo painel; login, serial e área sem gerente recusados. Área com nome repetido foi aceita. Falta transferir ponto entre carteiras|R1|DEF-004|Pendente|
|C2|Falhou|Seis extrações, 21 modalidades e sete sorteios à frente OK. Extração aceitou Prêmio Máximo 11|R1|DEF-002|Pendente|
|C3|Falhou|Limites, cotações, comissões, descarga e brinde OK. Lista de cotação mostra erro de propriedade|R1|DEF-003|Pendente|
|C4|Falhou|Bloqueio por ponto recusa a venda e `meios` fica vazio, mas a tela não mostra o bloqueio recém-salvo e o `validar` responde válido. Faltam banca, área e mínimo de 0,99|R1|B101, DEF-012|Pendente|
|C5|Não executado|Ensaio OK: ordem, área, coletor vazio, leitura única, versão velha recusada, aviso lido não editável, desativado some. Falta excluir rascunho|R1|—|—|
|C6|Não executado|Só criação de usuários U e MA e abertura das telas|R1|—|—|
|W1|Não executado|Só abertura das telas. PublicView negada ao Master|R1|—|—|
|W2|Falhou|SystemAccessLogList abre com erro; log de PHP indisponível por `log_errors` desligado; demais telas abrem|R1|DEF-008|Pendente|
|S1|Bloqueado|Ensaio OK no A71 e por REST: serial ausente, desconhecido, inativo e de outro dono recusados, exclusivo e multiusuário; falta POS e APK release|R1|—|—|
|S2|Falhou|Rotação, reuso, logout com os tokens no corpo, logoutAll, troca de senha e troca de operador OK. O limite de tentativas não atua no ambiente atual|R1|DEF-006, 011|Pendente|
|S3|Falhou|**Bloqueador.** Vendedor entra no painel, lê e altera pontos de todas as áreas. M, A, MA, G e U corretos|R1|DEF-001|Pendente|
|S4|Bloqueado|Sem acesso à infraestrutura|R1|—|—|
|S5|Bloqueado|Sem acesso à infraestrutura|R1|—|—|
|J-BIL-1-X|Não executado|Jogo inativo e sem modalidade na cópia; recusa por REST não exercitada|R1|—|—|
|J-C-4-34|Bloqueado|REST e painel: AP=500,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-CD-19-X|Bloqueado|REST e painel: AP=550,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-CI-5-X|Bloqueado|REST e painel: AP=500,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-CINST-38-41|Bloqueado|104 vendas conferidas, 5 premiadas; falta POS e APK release|R1|—|—|
|J-D-8-35|Bloqueado|REST e painel: AP=50,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-DD-12-36|Bloqueado|REST e painel: AP=150,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-DD3L-23-X|Bloqueado|REST e painel: AP=20,00, ZERO=0,00 (dois acertos completos; o esperado inicial de 10 era do executor); falta POS e APK release|R1|—|—|
|J-DD3La-31-X|Bloqueado|REST e painel: AP=10,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-DD3Li-29-X|Bloqueado|REST e painel: AP=10,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-DDCOMB-15-X|Não executado|Jogo inativo e sem modalidade na cópia; recusa por REST não exercitada|R1|—|—|
|J-DG1_2-16-X|Bloqueado|REST e painel: AP=10,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-DG1_5-11-39|Bloqueado|REST e painel: AP=15,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-DINST-39-42|Bloqueado|25 vendas conferidas, 2 premiadas; falta POS e APK release|R1|—|—|
|J-G-6-38|Bloqueado|REST e painel: AP=15,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-GCOMB-7-X|Bloqueado|REST e painel: AP=10,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-GINST-40-43|Bloqueado|37 vendas conferidas, 4 premiadas; falta POS e APK release|R1|—|—|
|J-LOT-37-25|Bloqueado|REST e painel: AP15=5000,00, AP14=0,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-LOT-37-26|Bloqueado|REST e painel: AP15=1000,00, AP14=0,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-LOT-37-27|Bloqueado|REST e painel: AP15=250,00, AP14=0,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-LOT-37-28|Bloqueado|REST e painel: AP15=80,00, AP14=0,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-LOT-37-29|Bloqueado|REST e painel: AP15=2,00, AP14=0,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-LOT-37-30|Bloqueado|REST e painel: AP15=8,00, AP14=0,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-LOT-37-31|Bloqueado|REST e painel: AP15=20,00, AP14=0,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-M-36-X|Bloqueado|REST e painel: AP=10,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-M-34-X|Bloqueado|REST e painel: AP=10,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-M-35-X|Bloqueado|REST e painel: AP=10,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-M-2-33|Bloqueado|REST e painel: AP=4000,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-MB-20-44|Não executado|Ver JB1|R1|—|—|
|J-MBP-28-3|Bloqueado|REST e painel: AP=100,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-MC-9-X|Bloqueado|REST e painel: AP=4500,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-MCD-18-X|Bloqueado|REST e painel: AP=4550,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-MCI-10-X|Bloqueado|REST e painel: AP=4500,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-MI-3-X|Bloqueado|REST e painel: AP=4000,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-MINST-22-40|Bloqueado|14 vendas conferidas; ramo premiado não observado|R1|—|—|
|J-PS-21-X|Não executado|Jogo inativo e sem modalidade na cópia; recusa por REST não exercitada|R1|—|—|
|J-PS1_2-26-X|Bloqueado|REST e painel: AP=10,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-QUI-25-5|Bloqueado|REST e painel: AP5=4000,00, AP4=120,00, AP3=15,00, AP2=0,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-QUI-25-6|Bloqueado|REST e painel: AP5=3000,00, AP4=90,00, AP3=12,50, AP2=0,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-QUI-25-7|Bloqueado|REST e painel: AP5=2500,00, AP4=75,00, AP3=10,00, AP2=0,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-QUI-25-8|Bloqueado|REST e painel: AP5=2000,00, AP4=60,00, AP3=7,50, AP2=0,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-QUI-25-17|Bloqueado|REST e painel: AP5=12,00, AP4=0,36, AP3=0,00, AP2=0,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-QUI-25-18|Bloqueado|REST e painel: AP5=40,00, AP4=1,20, AP3=0,00, AP2=0,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-QUI-25-19|Bloqueado|REST e painel: AP5=90,00, AP4=2,70, AP3=0,00, AP2=0,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-QUI-25-20|Bloqueado|REST e painel: AP5=230,00, AP4=6,90, AP3=0,00, AP2=0,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-QUI-25-21|Bloqueado|REST e painel: AP5=700,00, AP4=21,00, AP3=0,00, AP2=0,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-QUI-25-22|Bloqueado|REST e painel: AP5=900,00, AP4=27,00, AP3=0,00, AP2=0,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-QUI-25-23|Bloqueado|REST e painel: AP5=1200,00, AP4=36,00, AP3=0,00, AP2=0,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-QUI-25-24|Bloqueado|REST e painel: AP5=1500,00, AP4=45,00, AP3=0,00, AP2=0,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-QUI-25-32|Bloqueado|REST e painel: AP5=22,00, AP4=0,66, AP3=0,00, AP2=0,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-SEN-27-1|Bloqueado|REST e painel: AP6=1300,00, AP5=39,00, AP4=0,00, AP3=0,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-SEN-27-2|Bloqueado|REST e painel: AP6=900,00, AP5=27,00, AP4=0,00, AP3=0,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-SEN-27-4|Bloqueado|REST e painel: AP6=1800,00, AP5=54,00, AP4=0,00, AP3=0,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-SEN-27-9|Bloqueado|REST e painel: AP6=6000,00, AP5=180,00, AP4=30,00, AP3=0,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-SEN-27-10|Bloqueado|REST e painel: AP6=4000,00, AP5=120,00, AP4=25,00, AP3=0,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-SEN-27-11|Bloqueado|REST e painel: AP6=2600,00, AP5=78,00, AP4=15,00, AP3=0,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-SEN-27-12|Bloqueado|REST e painel: AP6=8,00, AP5=0,25, AP4=0,00, AP3=0,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-SEN-27-13|Bloqueado|REST e painel: AP6=18,00, AP5=0,54, AP4=0,00, AP3=0,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-SEN-27-14|Bloqueado|REST e painel: AP6=48,00, AP5=1,45, AP4=0,00, AP3=0,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-SEN-27-15|Bloqueado|REST e painel: AP6=150,00, AP5=4,50, AP4=0,00, AP3=0,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-SEN-27-16|Bloqueado|REST e painel: AP6=650,00, AP5=19,50, AP4=0,00, AP3=0,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-TD-14-37|Bloqueado|REST e painel: AP=1500,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-TD3L-24-X|Bloqueado|REST e painel: AP=10,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-TD3La-32-X|Bloqueado|REST e painel: AP=10,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-TD3Li-30-X|Bloqueado|REST e painel: AP=10,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-TG1_10-33-X|Bloqueado|REST e painel: AP=10,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-TG1_3-17-X|Bloqueado|REST e painel: AP=10,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-TG1_5-13-X|Bloqueado|REST e painel: AP=10,00, ZERO=0,00; falta POS e APK release|R1|—|—|
|J-PS1_5-X-X|Não executado|Ausente do catálogo|R1|—|—|
|V1A|Bloqueado|Ensaio OK no A71: palpite, valor, intervalos, carrinho, troca de jogo com aviso, confirmação; falta POS e APK release|R1|—|—|
|V2|Bloqueado|Ensaio OK no A71: câmera negada, Aut digitada, inválida e de outro vendedor recusadas; segunda via 1 aceita e 2 recusada por REST. Falta QR em outra tela [presencial]|R1|—|—|
|V3|Bloqueado|Ensaio OK no A71: corte antes do envio (zero e depois um bilhete), corte após gravar (um bilhete, três tentativas), reinício, outro operador, descarte com envio tardio 422. Falta POS e troca de rede física|R1|—|—|
|V4|Bloqueado|Ensaio OK: toque duplo, oito envios da mesma chave = um bilhete, dois terminais, virada das 16:30 (22 vendas antes, todas apuradas; as seguintes, recusadas) e corrida com fechamento; falta POS e APK release|R1|—|—|
|V5|Não executado|Ensaio OK: motivo curto, alheio, repetido, instantâneo, encerrado, pago e dia fechado recusados; repetir OK. Faltam sem permissão, prazo e cota|R1|—|—|
|R1|Não executado|Ensaio OK: antes da hora, incompleto, repetido e fora da grade recusados; lançar, limpar, relançar e encerrar nas quatro famílias. Falta conferir cada fase no aparelho|R1|—|—|
|R2|Não executado|Ensaio OK: sem motivo recusado, 200 → 0 → 200 sem resíduo (massa de Dezena no lugar dos 4000 previstos), pago travado, motivo no log. Feito com Master; falta repetir com Administrador|R1|—|—|
|F1|Bloqueado|Ensaio OK: B01 pago uma vez mesmo com resposta perdida, versão ausente ou errada, outro vendedor, perdedor e seis simultâneos; painel paga como BANCA sem mexer no caixa. Faltam prêmio vencido e sem permissão; falta POS e APK release|R1|—|—|
|F2|Não executado|Ensaio OK: L01 60 no A71 com resposta perdida, L02 36, chave repetida, alterada e excluída, outra carteira. Faltam lote no aparelho, inativo com saldo e saldo inicial −5|R1|—|—|
|F3|Não executado|Ensaio OK: retrato imutável, recusas, reabertura só M/A com motivo, novo retrato +1 e +0,10. Falta o aviso de reabertura no aparelho|R1|—|—|
|F4|Não executado|Ensaio OK: 13 telas do painel conferidas com a E1 antes da reabertura; caixa, comissão e movimento do app conferidos com o segundo fechamento (111/10/101/10,10/20/81); 93 dias aceitos e acima disso recusado. Faltam comissão oculta, pagamento em D+1 e exportações além da descarga|R1|—|—|
|F5|Falhou|Ensaio OK: 0,10/0,20/0,30/0,40/0,50/1,00; cotação geral paga 200 e específica 300. Previsão ignora palpite cotado|R1|DEF-005|Pendente|
|F6|Falhou|Excesso de 2 por posição, item, grupo, Todas e encerrado OK. O PDF sai vazio e sem erro quando `app/output` não aceita gravação|R1|DEF-007|Pendente|
|X0|Bloqueado|Sem ambiente isolado em HTTPS nem simulador confirmado; nenhum link foi criado|R1|—|—|
|X1|Bloqueado|Sem ambiente isolado em HTTPS nem simulador confirmado; nenhum link foi criado|R1|—|—|
|X2|Bloqueado|Sem ambiente isolado em HTTPS nem simulador confirmado; nenhum link foi criado|R1|—|—|
|X3|Bloqueado|Sem ambiente isolado em HTTPS nem simulador confirmado; nenhum link foi criado|R1|—|—|
|X4|Bloqueado|Sem ambiente isolado em HTTPS nem simulador confirmado; nenhum link foi criado|R1|—|—|
|X5|Bloqueado|Sem ambiente isolado em HTTPS nem simulador confirmado; nenhum link foi criado|R1|—|—|
|JI|Bloqueado|Ensaio OK: 180 vendas, janela, área desligada, trava de teto, modos N/C/A, pular, cancelamento no painel. Milhar premiada não observada|R1|—|—|
|JB1|Não executado|Ensaio OK: 9,99 sem brinde; 10 e 11 com brinde; milhar em primeiro paga 100, em segundo 0; MBP 100 e 1000. Avulsa só é recusada com cadastro inativo|R1|—|—|
|JX|Falhou|Ensaio OK por REST: por cada, rateado, 10º prêmio, divisão 3,34/3,33/3,33, mínimos. R$ 0,02 em dez posições foi sorteado e pagou 0,00. TG1/3 do 4º ao 6º foi aceito. A venda de 30 sem rateio esbarrou no limite de 5 e segue pendente|R1|DEF-005, 009, 010|Pendente|
|E1|Bloqueado|Ensaio OK: tabela inteira igual em centavos, conferida na hora pelo executor (P1 80/70/60/10, P2 40/36/36/0, P3 30/27/0/27, total 150/133/96/37). Falta réplica com BANCA e POS|R1|—|—|
|M01|Bloqueado|APK release não instalado (assinatura diferente, apontando para o servidor publicado) e POS ausente|R1|—|—|
|M02|Não executado|—|—|—|—|
|M03|Não executado|—|—|—|—|
|J0|Bloqueado|21 modalidades criadas e vendidas por REST; no A71 só uma amostra; falta POS e APK release|R1|—|—|
|M04-T|Não executado|—|—|—|—|
|M04|Bloqueado|Ensaio OK no A71 em venda, instantâneo, prêmio, caixa, comissão, movimento, resultados e fechamento; falta POS e APK release|R1|—|—|
|M05|Bloqueado|Ensaio OK no A71 para queda, reinício e troca de operador; falta POS e APK release|R1|—|—|
|M06|Bloqueado|Sem ambientes de versão preparados|R1|—|—|
|M07|Bloqueado|Depende de X0–X4|R1|—|—|

