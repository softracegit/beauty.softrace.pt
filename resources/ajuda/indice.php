<?php

use App\Models\User;

/*
 * Índice da área de Ajuda. Cada artigo é um ficheiro resources/ajuda/<tema>/<artigo>.md.
 * Como escrever e manter artigos: docs/dev/ajuda.md.
 */

$todos = [User::ROLE_ADMIN, User::ROLE_RECECAO, User::ROLE_PRESTADOR];
$gestaoERececao = [User::ROLE_ADMIN, User::ROLE_RECECAO];
$gestao = [User::ROLE_ADMIN];

return [

    // Temas, pela ordem em que aparecem. Sem artigos, o tema aparece com «Em breve».
    // 'subtemas' é opcional: só junta os artigos por títulos na página do tema; não entra no endereço.
    'modulos' => [
        'agenda' => [
            'titulo' => 'Agenda',
            'resumo' => 'Marcações, estados e tempo pessoal.',
            'descricao' => 'Tudo o que se faz na agenda: criar e mudar marcações, acompanhar o dia da equipa e bloquear horários.',
            'icone' => 'ph-calendar-dots',
            'cor' => '#d6336c',
            'perfis' => $todos,
            'posto' => true, // visível com o CRM bloqueado
            'subtemas' => [
                'marcacoes' => 'Marcações',
                'conhecer' => 'Conhecer a agenda',
            ],
        ],
        'booking' => [
            'titulo' => 'Booking online',
            'resumo' => 'Como os clientes marcam pela internet.',
            'descricao' => 'O que o cliente vê ao marcar online, o que chega à agenda e como configurar.',
            'icone' => 'ph-globe-hemisphere-west',
            'cor' => '#4263eb',
            'perfis' => $todos,
        ],
        'clientes' => [
            'titulo' => 'Clientes',
            'resumo' => 'Fichas, créditos e etiquetas.',
            'descricao' => 'Criar e encontrar fichas de clientes, ver o histórico, gerir créditos e usar etiquetas.',
            'icone' => 'ph-smiley',
            'cor' => '#7048e8',
            'perfis' => $gestaoERececao,
        ],
        'caixa' => [
            'titulo' => 'Caixa e pagamentos',
            'resumo' => 'Receber, faturar e fechar o dia.',
            'descricao' => 'Registar pagamentos, emitir faturas e abrir ou fechar a caixa.',
            'icone' => 'ph-cash-register',
            'cor' => '#2f9e44',
            'perfis' => $gestaoERececao,
        ],
        'catalogo' => [
            'titulo' => 'Catálogo',
            'resumo' => 'Serviços, variantes, extras e taxas.',
            'descricao' => 'Organizar os serviços, os preços e a duração, e definir quem faz o quê.',
            'icone' => 'ph-book-open',
            'cor' => '#1971c2',
            'perfis' => $gestao,
        ],
        'equipa' => [
            'titulo' => 'Equipa e lojas',
            'resumo' => 'Membros, horários e lojas.',
            'descricao' => 'Juntar pessoas à equipa, definir horários e gerir as lojas.',
            'icone' => 'ph-users-three',
            'cor' => '#e8590c',
            'perfis' => $gestao,
        ],
        'marketing' => [
            'titulo' => 'Marketing',
            'resumo' => 'Campanhas por SMS.',
            'descricao' => 'Enviar campanhas por SMS aos clientes.',
            'icone' => 'ph-megaphone',
            'cor' => '#c2255c',
            'perfis' => $gestaoERececao,
        ],
        'dashboards' => [
            'titulo' => 'Dashboards',
            'resumo' => 'Os números do dia e do período.',
            'descricao' => 'Ler os números de cada painel e perceber de onde vêm.',
            'icone' => 'ph-chart-pie-slice',
            'cor' => '#0c8599',
            'perfis' => $todos,
        ],
        'relatorios' => [
            'titulo' => 'Relatórios',
            'resumo' => 'Listas para consultar e exportar.',
            'descricao' => 'Consultar, filtrar e exportar relatórios.',
            'icone' => 'ph-chart-line-up',
            'cor' => '#5c940d',
            'perfis' => $gestaoERececao,
        ],
        'definicoes' => [
            'titulo' => 'Definições',
            'resumo' => 'Regras e preferências da loja.',
            'descricao' => 'Configurar a empresa, o booking, os lembretes, os pagamentos e as notificações.',
            'icone' => 'ph-gear',
            'cor' => '#495057',
            'perfis' => $gestao,
        ],
    ],

    // Cards por baixo da pesquisa: aparecem os 3 primeiros que a pessoa pode ver.
    'destaques' => [
        ['titulo' => 'Gerir marcações', 'resumo' => 'Criar, mudar e acompanhar as marcações do dia.', 'modulo' => 'agenda'],
        ['titulo' => 'Receber marcações online', 'resumo' => 'O que o cliente vê e como chega à agenda.', 'modulo' => 'booking'],
        ['titulo' => 'Conhecer os clientes', 'resumo' => 'Fichas, histórico e créditos num só lugar.', 'modulo' => 'clientes'],
        ['titulo' => 'Acompanhar os números', 'resumo' => 'O que mostra cada número da página inicial.', 'modulo' => 'dashboards'],
    ],

    'artigos' => [

        'agenda/criar-marcacao' => [
            'titulo' => 'Criar uma marcação',
            'subtema' => 'marcacoes',
            'resumo' => 'Marcar um cliente na agenda, com um ou mais serviços.',
            'ilustracao' => 'agenda-criar',
            'perfis' => $todos,
            'posto' => true,
            'sinonimos' => [
                'marcar', 'agendar', 'nova marcação', 'adicionar marcação', 'reservar', 'novo cliente', 'criar cliente',
                'encaixar', 'passado', 'serviço não aparece', 'variante', 'telefone', 'telemóvel já existe',
            ],
            'rotas' => ['agenda.index'], // páginas onde o «?» o sugere
            'depende_de' => [
                'public/template/js/agenda.js',
                'resources/views/agenda/index.blade.php',
                'resources/views/agenda/partials/oc-client-picker.blade.php',
                'app/Http/Controllers/CalendarController.php',
                'app/Rules/ClientFullName.php',
            ],
            'relacionados' => ['agenda/mudar-estado', 'agenda/guia-geral'],
            'revisto_em' => '2026-12-17',
        ],

        'agenda/mudar-estado' => [
            'titulo' => 'Mudar o estado',
            'subtema' => 'marcacoes',
            'resumo' => 'Chegou, iniciado e os outros estados de uma marcação.',
            'ilustracao' => 'agenda-estado',
            'perfis' => $todos,
            'posto' => true,
            'sinonimos' => [
                'estado', 'chegou', 'chegada', 'iniciar', 'começar', 'confirmar', 'confirmada', 'notificado', 'terminado', 'pago',
                'não consigo alterar', 'bloqueada', 'fechada', 'check-in',
            ],
            'rotas' => ['agenda.index'],
            'depende_de' => [
                'public/template/js/agenda.js',
                'resources/views/agenda/partials/oc-status-select.blade.php',
                'app/Http/Controllers/CalendarController.php',
                'app/Models/CalendarEvent.php',
                'app/Models/User.php',
                'app/Jobs/SendBookingReminderSmsJob.php',
                'app/Http/Controllers/BookingSmsActionController.php',
            ],
            'relacionados' => ['agenda/cancelar-ou-falta', 'agenda/criar-marcacao'],
            'revisto_em' => '2026-12-17',
        ],

        'agenda/cancelar-ou-falta' => [
            'titulo' => 'Cancelar ou registar uma falta',
            'subtema' => 'marcacoes',
            'resumo' => 'O que escolher, e o que acontece ao pré-pagamento.',
            'ilustracao' => 'agenda-cancelar',
            'perfis' => $gestaoERececao,
            'posto' => true,
            'sinonimos' => [
                'cancelar', 'desmarcar', 'anular', 'faltou', 'falta', 'não apareceu', 'no-show', 'prazo', 'reembolso', 'devolução', 'devolver',
                'sinal', 'depósito', 'crédito', 'carteira', 'reativar', 'recuperar marcação', 'enganei-me', 'remarcar',
                'motivo', 'motivos', 'razão', 'duplicada', 'engano', 'não conta como falta', 'correção',
            ],
            'rotas' => ['agenda.index', 'definicoes.motivos'],
            'depende_de' => [
                'public/template/js/agenda.js',
                'resources/views/agenda/index.blade.php',
                'resources/views/agenda/partials/cancel-marcacao-modal.blade.php',
                'resources/views/definicoes/motivos.blade.php',
                'app/Http/Controllers/TerminalReasonController.php',
                'app/Models/TerminalReason.php',
                'app/Http/Controllers/CalendarController.php',
                'app/Services/CancellationPolicyService.php',
                'app/Services/AppointmentCancellationService.php',
                'app/Services/AppointmentReactivationService.php',
                'app/Services/ClientWalletService.php',
                'app/Support/MarcacaoTerminalReasons.php',
            ],
            'relacionados' => ['agenda/mudar-estado', 'agenda/criar-marcacao'],
            'revisto_em' => '2026-12-18',
        ],

        // Página antiga, até ser substituída pelos artigos da fase 1.
        'agenda/guia-geral' => [
            'titulo' => 'Guia geral da agenda',
            'subtema' => 'conhecer',
            'resumo' => 'Vistas, tempo pessoal, mover marcações e pagamento.',
            'ilustracao' => 'agenda-geral',
            'vista' => 'ajuda.agenda',
            'perfis' => $todos,
            'posto' => true,
            'sinonimos' => [
                'vista semana', 'mover marcação', 'arrastar', 'mudar hora', 'almoço', 'bloquear horário',
            ],
            'rotas' => ['agenda.index'],
            'depende_de' => [
                'public/template/js/agenda.js',
                'app/Models/CalendarEvent.php',
                'app/Models/User.php',
            ],
            'relacionados' => ['agenda/criar-marcacao'],
            'revisto_em' => '2026-12-17',
        ],
    ],

    // Sugestões ao entrar na pesquisa, ainda escolhidas à mão: aparecem os 3 primeiros que a pessoa pode ver.
    'mais_pesquisados' => [
        'agenda/criar-marcacao',
        'agenda/cancelar-ou-falta',
        'agenda/mudar-estado',
        'agenda/guia-geral',
    ],

    // Dúvidas comuns da página inicial e do painel «?». Sem 'perfis', valem os do artigo.
    'duvidas' => [
        ['pergunta' => 'Como crio uma marcação?', 'artigo' => 'agenda/criar-marcacao'],
        ['pergunta' => 'Como indico que o cliente chegou?', 'artigo' => 'agenda/mudar-estado'],
        ['pergunta' => 'Como cancelo uma marcação?', 'artigo' => 'agenda/cancelar-ou-falta#cancelar-uma-marcacao'],
        ['pergunta' => 'O cliente não apareceu. O que faço?', 'artigo' => 'agenda/cancelar-ou-falta#registar-uma-falta'],
        ['pergunta' => 'O que acontece ao pré-pagamento quando se cancela?', 'artigo' => 'agenda/cancelar-ou-falta#o-que-acontece-ao-pre-pagamento'],
        ['pergunta' => 'Porque não consigo mudar o estado?', 'artigo' => 'agenda/mudar-estado#nao-consigo-mudar-o-estado'],
        ['pergunta' => 'Como marco para um cliente novo?', 'artigo' => 'agenda/criar-marcacao#cliente-novo'],
        ['pergunta' => 'Porque não aparece o serviço que quero?', 'artigo' => 'agenda/criar-marcacao#o-servico-nao-aparece-na-lista'],
    ],

    // Páginas do menu que ainda não têm artigo. Uma página nova no menu tem de ir para 'rotas' ou para aqui (HelpContentTest).
    'sem_artigo' => [
        'dashboard', 'dashboard.marcacoes', 'dashboard.ocupacao', 'dashboard.financeiro', 'dashboard.clientes', 'dashboard.equipa',
        'services.index', 'services.tecnicos', 'services.extras-equipa', 'extras.index', 'fees.index', 'materials.index',
        'clientes.index', 'clientes.create',
        'marketing.campanhas-sms',
        'lojas.index', 'lojas.create',
        'equipa.index', 'equipa.create',
        'relatorios.organizacao', 'relatorios.vendas', 'relatorios.marcacoes', 'relatorios.comissoes', 'relatorios.caixa',
        'relatorios.sms', 'relatorios.booking-funnel', 'relatorios.booking-pagamentos',
        'ai.index',
        'definicoes.empresa', 'definicoes.equipa', 'definicoes.tempo-pessoal', 'definicoes.marcacoes', 'definicoes.lembretes',
        'definicoes.textos-legais', 'definicoes.pagamentos', 'definicoes.etiquetas', 'definicoes.notificacoes',
        'activity.index', 'year-recap.show',
    ],
];
