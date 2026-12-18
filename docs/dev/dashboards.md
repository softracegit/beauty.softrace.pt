# Dashboards

Rotas (`routes/web.php`): `dashboard` (Resumo), `dashboard.marcacoes`, `dashboard.financeiro` (+ `dashboard.financeiro.equipa`, AJAX), `dashboard.ocupacao`, `dashboard.clientes`, `dashboard.equipa`, `dashboard.resumo.periodo` (POST, guarda a tab do Resumo).
Detalhe / ações: `dashboard.detalhe.marcacoes` (lista por trás de um número), `dashboard.clientes.recuperar` (lista "a recuperar"), `dashboard.clientes.contacto` (POST, regista contacto).
Controller: `app/Http/Controllers/DashboardController.php`. Dashboards só para admin (prestador → 403/redirect). Com o posto bloqueado, ninguém (nem o admin) abre os dashboards: `/dashboard` mostra a página do posto e o resto redireciona para a agenda (ver "Posto bloqueado"). Exceção: a receção pode usar `dashboard.clientes.recuperar` (sem CSV), `dashboard.clientes.contacto` e `dashboard.detalhe.marcacoes` (só métricas `rec_*`) (`User::canAccessRoute`), que aparecem na sua página inicial. Página da receção: cartões de hoje (marcações, por chegar, a decorrer agora, já decorridas; 2.ª linha: faltas hoje, canceladas hoje, marcações da semana e do mês; sem horas agendadas, clientes atendidos nem faltas do mês), "Quadro do dia" (`partials/quadro-do-dia`, o mesmo do posto, via `PostoDashboardService::rececao`), e por baixo "Clientes a recuperar" a toda a largura; sem "Resumo do dia" nem "Serviços mais realizados" (ficam só na página da técnica). "Por chegar", "A decorrer agora" e "Canceladas hoje" usam as métricas `posto_*` (`posto_canceladas` só na receção) (também abertas à receção em `RECECAO_METRICS`).

Página da técnica (`dashboard.prestador` com `tecnicaHome`, `DashboardController::tecnicaHome`):
- "O meu dia" (`partials/o-meu-dia`): a coluna dela no quadro (`PostoDashboardService::tecnica`), com agora, estado e todas as marcações seguintes de hoje.
- Hoje: marcações, por chegar, já feitas (métricas `posto_*` pelo horário, filtro `tecnica` = ela) e horas agendadas.
- Mês: marcações este mês; "Saíram com a próxima marcação" (rebooking do mês até hoje, `EquipaProdutividadeService::visits`); "Clientes novas que voltaram" (últimos 3 meses, `EquipaRetornoService::clients`, taxa sem as "a aguardar"); "Agenda preenchida esta semana" (a conta do Equipa, `equipaBuildCardsByPeriod`).
- Os números abrem listas (`TECNICA_METRICS`): o controller força `tecnica` = ela e a loja atual, sem fichas, contactos (`sem_contactos` esconde o telemóvel no retorno) nem CSV. `EnsureBackofficeAccess` deixa a técnica abrir `dashboard.detalhe.marcacoes`; o controller decide as métricas.
- "A minha semana" (`partials/a-minha-semana`): cada dia (seg–dom) com horas marcadas, pausas e horário, pela mesma conta do Equipa (`equipaBuildCardsByPeriod` com um período por dia, por isso batem com "Agenda preenchida esta semana"); sem horário = "Folga". Fica lado a lado com as vagas.
- "As minhas próximas vagas" (`partials/as-minhas-vagas`, `TecnicaVagasService`): blocos livres de 30 min ou mais no horário dela, de hoje (a partir de agora) até 7 dias (máx. 5 dias com vagas, 4 blocos por dia). Mesmas regras do booking: horário da técnica dentro do da loja, feriados, marcações e tempo pessoal (sem canceladas/anuladas/faltas) e reservas em curso. Cada bloco abre a agenda nesse dia e hora (`?date=&time=`).
- Sem "Resumo do dia" (substituído pelo "O meu dia") nem "Serviços mais realizados". Sem valores em €.
- "1.ª visita" (cliente sem marcações válidas antes de hoje) e "Faz anos" (aniversário no dia da marcação; 29/02 conta a 28/02) aparecem no "O meu dia", no quadro da receção/posto e no "Amanhã por confirmar" do posto. Na agenda, o painel da cliente nos offcanvas mostra os mesmos badges, centrados por baixo das etiquetas (`oc-client-selected-panel`, `agendaOcRenderBirthdayBanner`). O "1.ª visita" vem de `client_first_visit` (só no detalhe da marcação, `CalendarController::clientFirstVisitForEvent`; na nova marcação não aparece). O aniversário só conta no próprio dia da marcação (`Client::birthdayHighlight`, também o ícone na grelha); já não há "fez/vai fazer anos este mês". Nas listas do offcanvas dos números, as marcações **de hoje** mostram só o ícone (calendário com estrela (`ph-calendar-star`) = 1.ª visita, bolo = faz anos hoje, texto no title): `DashboardDrilldownService::marcarHoje` (kinds `events`, `rebooking`, `por_receber`; duas consultas por lista). Marcações de outros dias: nada. Nas listas de clientes (Clientes, Equipa → retorno, dados em falta): calendário com estrela se a 1.ª marcação válida da cliente for hoje, bolo se fizer anos hoje.
- Cores dos estados (badges, cartões, gráficos, relatório de marcações): `CalendarEvent::statusTone` — faltou vermelho (danger), cancelado amarelo (warning), terminado/pago verde, confirmado/chegou/iniciado azul, o resto cinzento. Faltas sempre a vermelho e canceladas a amarelo em todo o lado (Receita perdida: canceladas em tons de amarelo).
- Equipa: o total de marcações e, em cada técnica, marcações / concluídas / por concluir abrem listas (`equipa_marcacoes`, `equipa_concluidas`, `equipa_por_concluir`), com a mesma conta de `equipaBuildCardsByPeriod` (sem canceladas, anuladas, faltas nem marcações sem estado; só técnicas ativas). Sem link para o relatório.
- Ficha técnica (alergias, contraindicações, última visita) ainda não aparece: os campos ainda não estão a ser preenchidos no CRM real. Quando estiverem, mostrar no "O meu dia".

## Filtro de período partilhado
- Partial `resources/views/dashboard/partials/period-filter.blade.php`: cabeçalho (título + filtro de loja) e barra Hoje · Amanhã · Semana · Mês · Ano + De/até + Filtrar.
  - Parâmetros: `title`, `action`, `formId`, `period`, `groupingRequested`; opcionais `extraHidden`, `action_button`, `tabs`, `clientTabs`.
  - `clientTabs = true` (Resumo): os atalhos trocam no browser (`data-dm-tab`), só o intervalo é submetido.
- Estilos comuns: `resources/views/dashboard/partials/dm-styles.blade.php` (`dm-filterbar`, `dm-kpis`, `dm-trend`, `dm-grid-2/3`, `dm-table`, `dm-empty`…).
- Resolução do período: `MarcacoesDashboardService::resolvePeriod($periodo, $desde, $ate, $today)` → `key, start, end, prev_start, prev_end, label, prev_label, prev_short, days`. Períodos: hoje, amanha, semana, mes, ano, intervalo (máx. 3 anos).
- Agrupamento dos gráficos: `resolveGrouping()` (auto: ≤45 dias → dia, ≤180 → semana, senão mês). `buckets()` / `bucketKey()`.
- Comparação: `comparisonWindow()` — período a decorrer compara até ao mesmo ponto do anterior; período futuro não compara.
- **Sessão:** cada dashboard guarda o seu período (`dashboard.periodo.<dashboard>`) via `DashboardController::dashboardPeriodInput()`. Por omissão: Mês. **Resumo: abre sempre em Hoje** (não guarda na sessão, `$remember = false`); o período só vem do URL.
- **Mudar de loja** (`partials/store-context-filter`, com `formId`) submete o formulário do período: mantém o período à vista (no Resumo o JS das tabs atualiza o `periodo` escondido).
- Truque do form: `periodo` escondido primeiro; o botão clicado (`name=periodo`) vem depois e ganha.

## Por dashboard
| Dashboard | Serviço / origem dos dados | Notas |
|---|---|---|
| Resumo | `DashboardController::resumo` (`resumoKpiPorPeriodo`, `resumoMarcacoesOpsPorPeriodo`) | Tabs Ontem…Mês pré-calculadas; "Ano" e intervalo pedidos ao servidor (Ano é pesado). Números de marcações clicáveis |
| Marcações | `Services/Dashboard/MarcacoesDashboardService::build` | Sem valores em €. Agenda vs Booking conta desde `canais_desde` (2026-08-01). Números clicáveis |
| Financeiro | `FinanceiroDashboardService` + `FinancialDashboardService` + `ReceitaPerdidaService` | Equipa via AJAX com cache (6 h período fechado, 5 min a decorrer). Cartão "Receita perdida" |
| Ocupação | `DashboardController::ocupacao` + helpers `ocupacao*` | Hoje/Semana/Mês sempre visíveis + período escolhido. A secção "Otimizar agenda — colar marcações" foi retirada (dez. 2026) |
| Clientes | `ClientesDashboardService` + `ClientesRetencaoService` | Atendido = marcação válida (exclui cancelado/anulado/faltou); Novo = 1.ª marcação de sempre no período. Cartão "Clientes a recuperar" |
| Equipa | `DashboardController::equipa` + `equipaBuildCardsByPeriod` + `EquipaProdutividadeService` + `EquipaRetornoService` | Cartões por técnica + totais; tabelas "Receita por hora e rebooking" e "Retorno dos clientes novos" |

## Números clicáveis (offcanvas)
- Offcanvas partilhado: `partials/drilldown-offcanvas.blade.php` (markup, CSS e JS; incluir uma vez por página). Mesmo arredondamento do offcanvas da agenda (20px à esquerda).
- Um elemento abre o offcanvas com `data-dd-metrica` + `data-dd-desde` + `data-dd-ate` (Y-m-d, fuso da loja) e `data-dd-title`; ou com `data-dd-url` (URL completo de outra lista HTML). Ctrl/⌘-clique num `<a>` segue o `href`.
- No Resumo: parâmetro `drill` do `partials/ops-kpi-card.blade.php` (`['metrica','desde','ate','title']`).
- `DashboardDrilldownService`: ≤ 50 linhas + "Ver tudo no relatório" (quando há filtro equivalente) + exportar CSV (`formato=csv`, `;` com BOM). Linhas genéricas (data?, nome, detalhe, etiqueta, valor). Cada métrica replica a regra do número (ver o docblock da classe):
  - Resumo: `marcacoes_todas`, `ativas`, `concluidas`, `faltas`, `canceladas`; `resumo_atendidos` (o número conta **marcações** passadas não canceladas, incl. faltas/anuladas — regra antiga de `resumoKpiPorPeriodo`); `sem_telemovel` / `sem_email` / `sem_aniversario` (fichas da organização).
  - Marcações: `marcacoes`, `realizadas`, `futuras`, `faltas`, `canceladas`, `clientes`, `confirmadas`, `nao_confirmadas`, `canal_agenda`, `canal_booking`, `servico` (+ `servico`/`categoria` pelo nome, como o cartão); tabela Equipa = as mesmas com `tecnica`.
  - Financeiro: `canceladas_fora_prazo` / `_com_aviso` / `_sem_info` (receita perdida), `por_receber` (Pendentes; mostra o valor em falta).
  - Clientes: `clientes_atendidos`, `clientes_novos`, `clientes_recorrentes` (regra de `ClientesDashboardService`).
  - Página inicial da receção (`dashboard/prestador.blade.php`): `rec_marcacoes`, `rec_faltas`, `rec_decorridas`, `rec_atendidos` (regra de `PrestadorDashboardService::buildMetrics`). É o que a receção pode abrir (`RECECAO_METRICS`, só a loja atual); as restantes dão 403.
  - Equipa: `retorno_novos` / `retorno_voltaram` / `retorno_aguardar` (`EquipaRetornoService::clients`), `rebooking_visitas` (`EquipaProdutividadeService::visits`), com `tecnica` (user_id; 0 = sem técnica).
- Ligar um número novo: `{!! DashboardDrilldownService::attrs($metrica, $desde, $ate, $titulo, ['tecnica' => …]) !!}` no elemento (gera `data-dd-url` + `data-dd-title`), `role="button" tabindex="0"`; classes `dd-cell` (+ `dd-cell-num`), `dd-clickable`, `dd-clickable-row`; incluir o `drilldown-offcanvas` na página.
- Relatório de marcações: estados extra para o "Ver tudo" bater certo — `MarcacoesReportEstadoFilter::SEM_ANULADAS` (`marcacoes`) e `VALIDAS` (`validas`).

## Cancelamentos e Faltas (dashboard Marcações)
Partial `partials/cancelamentos-faltas.blade.php` (2 tabs) + `partials/motivos-table.blade.php`; números em `MarcacoesDashboardService::cancellations` / `noShows`.
- **Correções da agenda** (motivos com `is_correction` nas Definições; por omissão engano, testes, duplicada) ficam à parte, fora do total, das % e do «quem cancelou». O cartão «Canceladas» do topo, a tabela Equipa, o Resumo e o relatório continuam com todas.
- **Quem cancelou** (`quemCancelou`): `cancelled_by`; nas antigas só quando o motivo não deixa dúvidas (texto automático do booking/SMS, «Cliente pediu para cancelar»); o resto é «Sem registo».
- **Antecedência, < 24 h e prazo:** só cancelamentos de clientes, com a base à vista. O prazo também deixa de fora os que não contam como falta (`incident_waived_at`). Nos da loja `avisou_dentro_prazo` é sempre `true`, por isso não contam. Com o prazo corrigido pela receção (`notice_overridden`) não há antecedência: a data gravada é a do registo.
- **Motivos** (`motivo`, com `TerminalReasonCatalog`): motivo das Definições pelo `terminal_reason_id` (ou pelo texto, nas antigas) → esse motivo com o nome atual (chave `m{id}`); vazio / «Importado Zappy» → sem motivo; texto automático → cancelado online; resto → «Outros motivos» (o texto aparece na lista e no CSV). Só agrupa, a BD não muda.
- **Cancelamentos por canal** (`MarcacaoTerminalReasons::linhaCancelamento`): a tabela agrupa por onde foi feito o cancelamento — Booking (motivo escrito pela cliente / sem motivo, porque cada texto é diferente), Agenda (motivos das Definições, «Outra razão», sem motivo) e Sem registo. Canal = `calendar_events.cancellation_channel` (`agenda`, `conta`, `sms`, gravado desde 18/12/2026); nas antigas só quando não há dúvida (texto automático do booking → Booking; motivo das Definições ou «loja» → Agenda); texto livre antigo → Sem registo. Filtros das listas: `canal` e `motivo` (chave dentro do canal). Lista e CSV mostram «Cancelada em».
- Faltas: «Clientes com faltas» está nesta tab (8 primeiras + «Ver todas»).
- Métricas: `cancelamentos` (filtros `motivo`, `quem`), `cancelamentos_24h`, `cancelamentos_prazo`, `correcoes`, `faltas` com `motivo`, `faltas_clientes`, `faltas_repetentes`. Sem link para o relatório (não tem filtro equivalente).

## Origem do booking (dashboard Marcações)
4.º bloco de «Confirmação e origem» (`MarcacoesDashboardService::bookingLinks`): link geral, links das técnicas (e número por técnica) e sem registo. Soma = «pelo booking». Conta a técnica do link, mesmo que a marcação mude para outra. Métricas `link_geral`, `link_tecnica` (filtro `agente` = `agents.id`; 0 = técnica removida), `link_sem_registo`. Gravação: ver `booking.md`.

## Clientes a recuperar (dashboard Clientes)
- `ClientesRetencaoService` — situação de hoje, não depende do período.
  - **Em risco:** ≥ 3 visitas; intervalo habitual = mediana dos dias entre visitas (dias diferentes); sem nada marcado e ≥ max(14, 1,5 × intervalo) dias desde a última; até 12 meses.
  - **Sem próxima marcação:** última visita nos últimos 60 dias e nada marcado.
  - Visita = marcação passada sem cancelada/anulada/falta.
- Ações por cliente (`partials/retencao-rows` + `retencao-script`): Ligar (`tel:`), WhatsApp (`wa.me` com mensagem formal + link do booking via `BookingPublicUrl::storeBase`), Contactado.
- Tabela `client_contacts` (`ClientContact`: canal, motivo `em_risco`/`sem_proxima`, nota, quem, quando). Contactado depois da última visita → sai das listas 14 dias (`CONTACT_SNOOZE_DAYS`).

- Cartão partilhado `partials/retencao-card.blade.php` (`$retencao`, `$canExport`): dashboard Clientes (admin) e página inicial da receção.
- **Resultado dos contactos** (`ClientesRetencaoService::contactResults`): contactos dos últimos 30 dias (1 por cliente, o primeiro) → marcou se foi criada uma marcação (não anulada) nos 14 dias seguintes; taxa = marcaram ÷ contactados ("até agora": os "a aguardar" ainda podem marcar), igual à parte verde da barra; também por canal.

## Para fazer hoje — GUARDADO, não está em uso
Retirado das páginas em dez. 2026 a pedido do Daniel (boa ideia para mais tarde). O código ficou no projeto, sem uso; para voltar a ligar basta passar `paraFazerHoje` em `DashboardController::resumo` (admin e ramo `isRececao`) e incluir o partial.
- `ParaFazerHojeService` + `partials/para-fazer-hoje.blade.php` (`$hoje`, `$showAmounts` — valores em € só para o admin).
  - Confirmar amanhã: marcações de amanhã agendadas/notificadas/sem estado (WhatsApp com pedido de confirmação, abrir na agenda `?event=ID`, "Ver amanhã" `?date=`).
  - Por pagar: marcações dos últimos 30 dias já passadas com valor em falta (`MarcacaoMoneyBatch::amountDue`, como os "Pendentes" do Financeiro).
  - Aniversários: clientes com visita nestas lojas nos últimos 12 meses que fazem anos nos próximos 7 dias (29/02 → 28/02).
- Receção: seria no ramo `isRececao` de `DashboardController::resumo` (só sem modo posto); view `dashboard/prestador.blade.php`.

## Posto bloqueado (`dashboard/posto.blade.php`)
Cabeçalho: "Olá, Receção {loja}" e "Resumo da loja — {mês ano}.", como na receção.
Para quem cobre a receção umas horas com o CRM bloqueado (qualquer perfil). `DashboardController::resumo` mostra-a antes de tudo quando `CrmPrivacyLock` está ativo; dados em `PostoDashboardService::build`.
- Números de hoje, pelo horário (quase ninguém marca "chegou"/"iniciado"): por chegar (ainda não começou), a decorrer agora (dentro do horário), concluídas (horário acabou, ou terminado/completo antes), faltas (estado "faltou"). Os quatro somam as marcações de hoje (sem canceladas). Mais amanhã por confirmar (sem estado/agendado/notificado). Contam com `DashboardDrilldownService::eventsQuery` → métricas `posto_*`, as mesmas das listas.
- Quadro do dia por técnica (agentes ativos + quem tiver marcações hoje): agora (marcação ou tempo pessoal, pela hora; uma marcação já terminada/completa deixa a técnica livre), "Ocupada até / Em pausa até / Livre até HH:MM · X min" e as 4 próximas. Canceladas, anuladas e faltas não entram.
- Amanhã por confirmar: 8 primeiras + "Ver todas" (offcanvas).
- Sem €, contactos, fichas nem CSV. Cada marcação abre na agenda (`agenda.index?event=ID`); na lista do offcanvas o nome vai para a agenda e há um botão de agenda à direita.
- Links `agenda?event=ID` de outra loja: `CalendarController::redirectToEventStore` acrescenta `?loja=` (o `SetCurrentStore` grava a loja na sessão) se o utilizador tiver acesso a essa loja; com o posto bloqueado não muda de loja. Teste: `tests/Feature/Agenda/AgendaEventStoreSwitchTest`.
- Esse `?loja=` da agenda não muda o filtro «Todas / loja» dos dashboards nem dos relatórios: só o seletor dessas páginas o muda (ver `arquitetura.md`). Teste: `StoreFilterPreferenceTest`.
- Acesso: `EnsureCrmUnlocked` e `User::canAccessRoute` só deixam `dashboard` e `dashboard.detalhe.marcacoes` (mais agenda, notificações e o próprio bloqueio); `EnsureBackofficeAccess` deixa a técnica abrir `dashboard.detalhe.marcacoes`. No controller, com bloqueio só passam métricas `posto_*` (as outras → 403), sempre da loja atual, sem CSV. Com o posto bloqueado a loja fica presa à da sessão: `SetCurrentStore::resolveActiveStore` ignora `?loja=` e o cookie (senão um link de outra loja sem PIN desbloqueava o CRM).

## Receita perdida (dashboard Financeiro)
- `ReceitaPerdidaService`: valor das faltas e canceladas do período (serviços + extras + taxas, `MarcacaoMoneyBatch::chargeSubtotal`) menos sinais retidos.
- Grupos: faltas, canceladas fora do prazo, com aviso (`avisou_dentro_prazo`), sem registo do prazo. Nas com aviso o sinal vira crédito → não conta como retido.
- `pct_marcado` = perdido ÷ (previsto + valor das perdidas). Quantidades abrem o offcanvas (`faltas` / `canceladas`).

## Equipa: receita por hora, rebooking, retorno dos novos
- `EquipaProdutividadeService`:
  - Receita por hora = vendas pagas das marcações `completo` da técnica (as mesmas do "Faturado") ÷ horas dessas marcações. Atribuição pelo `user_id` da marcação (o Financeiro → Equipa usa regras de comissão e pode diferir em marcações com várias técnicas).
  - Rebooking = visitas em que a cliente tem outra marcação (não anulada) noutro dia, criada até ao fim do dia da visita. Só desde `config('year-recap.canais_desde')` (antes: importadas do Zappy, `created_at` não é real).
- `EquipaRetornoService`: novas = 1.ª visita válida de sempre no período (conta para a técnica dessa visita); voltou = outra visita noutro dia até 60 dias depois (já feita ou marcada); "a aguardar" fica fora da taxa.

## Testes
`tests/Feature/Dashboard/`: `MarcacoesDashboardTest`, `CancelamentosFaltasTest` (cancelamentos, faltas e origem do booking: números = listas), `FinanceiroDashboardTest`, `OcupacaoDashboardTest`, `PrestadorDashboardTest`, `DashboardDrilldownTest`, `ClientesRetencaoTest`, `ReceitaPerdidaRetornoTest`, `EquipaProdutividadeTest`, `ParaFazerHojeTest`, `DrilldownMaisNumerosTest` (cada lista = o número que a abre), `RececaoHomeTest`, `PostoDashboardTest` (posto bloqueado: dashboards fechados também para admin, números = listas, quadro por técnica), `TecnicaHomeTest` (página da técnica: números = listas, só as dela, sem contactos nem CSV, 1.ª visita, próximas vagas).
Nos dados do `DashboardTestDataSeeder` o rebooking dá 0% (todas as marcações têm `created_at` = dia do seed).

## Próximos passos planeados
- (Passos 1–4, resultado dos contactos, receção, posto bloqueado e página da técnica feitos em dez. 2026.) A receção ficou com o quadro do dia e os números por horário do posto. Ideias: voltar a ligar o "Para fazer hoje"; templates das mensagens de WhatsApp nas definições; objetivo do mês.

## Gráficos clicáveis
Clicar numa barra, ponto ou fatia abre a mesma lista do offcanvas (`window.dashDrillOpen(params, título)` e `window.dashDrillChartEvents(fn)` em `partials/drilldown-offcanvas`; classe `.dd-chart` no contentor = cursor de mão). Cada barra = a sua lista (testado em `DrilldownMaisNumerosTest::test_graficos_clicaveis_batem_com_as_listas`).
- Marcações → evolução: o separador ativo escolhe a métrica (total `marcacoes`, realizadas `ativas`, faltas, canceladas, booking `canal_booking`); o intervalo de cada barra vem em `series.ranges` (`MarcacoesDashboardService::bucketRanges`, cortado ao período). A linha do período anterior não abre. Donut dos estados → `marcacoes_estado` (filtro `estado`; sem estado = agendado).
- Ocupação → pico por hora (`ocupacao_hora`, filtro `hora`) e dias da semana (`ocupacao_dia`, filtro `dia`, 0 = domingo): sem canceladas nem anuladas, só técnicas ativas, hora local de início. O gráfico passou a excluir também as anuladas.
- Clientes → evolução: coluna = `clientes_atendidos`, pontos = `clientes_novos` / `clientes_registados` (fichas criadas no período, por organização). O cartão Registados também abre a lista.
- Resumo → fatia "Sem dados" dos donuts (telemóvel, email, aniversário) = listas `sem_*`; clientes atendidos por mês = `resumo_atendidos` desse mês (os dois anos).
- Financeiro → receita: barra "Faturado" abre o **relatório de vendas** desse dia/semana (`vendas_desde`/`vendas_ate`); barra "Por faturar" abre o offcanvas `por_faturar` (como `por_receber`, mas também as futuras; os valores somam a barra); a linha do período anterior não abre. Donut dos métodos → relatório de vendas do período com `vendas_metodo` (filtro novo no relatório, também no export/PDF; `VendasReportService::METODO_SEM` = sem método).
- Resumo → vendas do ano (por mês, os dois anos) e vendas do mês (por dia) → relatório de vendas desse mês / dia. Mesmo critério nos dois lados: vendas pagas de marcações concluídas, pela data da marcação (testado em `test_graficos_de_vendas_batem_com_lista_e_relatorio`).
