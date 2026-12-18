{{-- Guia antigo, até ser substituído pelos artigos em resources/ajuda/agenda. --}}
<link href="{{ asset('template/vendor/remixicon/remixicon.css') }}" rel="stylesheet">
<section class="ajuda-section">
    <h2 id="visao-geral">Visão geral</h2>
    <p>
        A agenda mostra as marcações da equipa organizadas por colaborador (colunas) e por hora (linhas).
        Marcações feitas online aparecem automaticamente; também pode criar marcações manualmente a partir do CRM.
    </p>
    <ul>
        <li><strong>Receção e administradores</strong> — veem toda a equipa ativa e visível na agenda.</li>
        <li><strong>Prestadores</strong> — veem apenas a própria coluna e as respetivas marcações.</li>
    </ul>
    @include('ajuda.partials.visuals.grid')
</section>

<section class="ajuda-section">
    <h2 id="navegacao">Navegação e vistas</h2>
    <p>Na barra superior da agenda encontra os controlos principais:</p>
    @include('ajuda.partials.visuals.toolbar')
    <p class="mt-3 mb-0">
        A vista <strong>Dia</strong> é a principal para o dia-a-dia: cada coluna corresponde a um membro da equipa,
        ordenado conforme definido em <em>Definições → Equipa</em>. Use o seletor de vista para mudar para Semana ou 3 dias.
    </p>
</section>

<section class="ajuda-section">
    <h2 id="tempo-pessoal">Tempo pessoal</h2>
    <p>
        Use o tempo pessoal para bloquear horários que não estão disponíveis para clientes — almoço, formação,
        reuniões ou outros compromissos.
    </p>
    @include('ajuda.partials.visuals.event-types')
    <p class="mb-0">
        Crie via <strong>Adicionar → Tempo pessoal</strong> ou clique num slot vazio e escolha essa opção.
    </p>
</section>

<section class="ajuda-section">
    <h2 id="editar-mover">Editar e mover</h2>
    @include('ajuda.partials.visuals.drag-demo')
    <p class="mb-0 text-muted small mt-3">
        Nem todas as ações estão disponíveis para todos os perfis ou tipos de evento (por exemplo, marcações online já pagas).
    </p>
</section>

<section class="ajuda-section">
    <h2 id="pagamento">Pagamento e checkout</h2>
    <p>A receção e a administração registam o pagamento na marcação, no botão <strong>Pagamento</strong>:</p>
    <ul>
        <li>Dinheiro, MB WAY, transferência, cartão ou outros métodos configurados.</li>
        <li><strong>Pré-pagamento</strong> — o que já foi pago antes vem descontado.</li>
        <li><strong>Créditos</strong> — o saldo do cliente pode ser usado no pagamento.</li>
    </ul>
    <p class="mb-0 text-muted small">
        Alguns pagamentos podem exigir caixa aberta. Se vir um aviso nesse sentido, abra a caixa antes de continuar.
    </p>
</section>

<section class="ajuda-section">
    <h2 id="faqs">Perguntas frequentes</h2>
    @include('ajuda.partials.faq', ['items' => [
        [
            'id' => 'faq-colaboradores',
            'question' => 'Porque não vejo todos os colaboradores na agenda?',
            'answer' => 'Só aparecem membros da equipa com estado ativo e marcados como visíveis na agenda. Verifique em Definições → Equipa o estado e a visibilidade de cada colaborador.',
        ],
        [
            'id' => 'faq-horario',
            'question' => 'Posso marcar fora do horário de funcionamento?',
            'answer' => 'Sim. A agenda avisa que o horário está fora do habitual, mas deixa criar a marcação. Para ver as horas todas, ligue o botão 24h no topo da agenda.',
        ],
        [
            'id' => 'faq-online',
            'question' => 'Uma marcação online não aparece. O que fazer?',
            'answer' => 'Confirme que não foi cancelada ou anulada. Use o botão Atualizar na barra da agenda. Se persistir, confirme o dia e o filtro da equipa.',
        ],
        [
            'id' => 'faq-prestador',
            'question' => 'Sou prestador — o que posso fazer na agenda?',
            'answer' => 'Vê apenas a sua coluna. Pode criar e alterar as suas marcações e passá-las para Chegou ou Iniciado. Pagamentos, faltas e cancelamentos são registados pela receção ou pela administração.',
        ],
    ]])
</section>
