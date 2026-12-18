# Área de Ajuda

Base de conhecimento «como faço isto?». Artigos em Markdown, pesquisa no browser e painel «?» com a ajuda da página aberta.

## Ficheiros
- Artigos: `resources/ajuda/<tema>/<artigo>.md`. Endereço: `/ajuda/<tema>/<artigo>` (não mudar depois de publicado).
- Índice: `resources/ajuda/indice.php` (`modulos` = temas, `destaques`, artigos, dúvidas e `sem_artigo`).
- Lógica: `app/Support/HelpCenter.php`, `HelpController`. Views em `resources/views/ajuda`; painel em `partials/ajuda-painel.blade.php`.
- `public/template/js/ajuda.js` e `css/ajuda.css` são carregados em todas as páginas do CRM.
- `agenda/guia-geral` é a página antiga (`vista` em vez de `.md`). Sai quando os artigos da fase 1 a cobrirem.

## Estrutura
- **Tema → artigo.** São os dois níveis do endereço. `subtemas` é opcional e só junta os artigos por títulos na página do tema e no menu do artigo: mudar um artigo de subtema não muda o endereço.
- Usar subtemas a partir de uns 6 artigos. Com subtemas, cada artigo do tema tem de indicar o seu.
- Um tema sem artigos aparece com «Em breve». Cada tema tem `perfis`, `posto`, `icone` (Phosphor duotone) e `cor`.
- Início: `destaques` (os 3 primeiros que o perfil vê), dúvidas frequentes e todos os temas.
- O texto vem do Markdown; o aspeto (colunas, cards, menus) vem das views Blade e de `ajuda.css`.
- `mais_pesquisados` (índice): até 3 artigos que o perfil vê, mostrados ao entrar na pesquisa sem texto. Por agora são escolhidos à mão; ainda não se registam pesquisas.
- Pesquisa: as sugestões abrem por cima do conteúdo (página e painel «?») e fecham ao clicar fora, com Tab, com Esc ou ao escolher uma.

## Escrever um artigo
1. Confirmar cada passo no código. Não copiar textos antigos sem verificar.
2. Criar o `.md`, sem título (vem do índice). Começar pela resposta; depois os passos numerados e «Bom saber».
3. Juntar ao índice: `perfis`, `posto`, `sinonimos`, `rotas` (onde o «?» o sugere), `depende_de`, `revisto_em`. Tirar a página de `sem_artigo`.
- Tom neutro («Carregar em…»), com «cliente» e «profissional»: serve qualquer negócio. Nada específico de uma loja.
- **«Nomes do ecrã» entre aspas angulares, tal como aparecem.** Só para isso: um teste confirma que existem.
- Ligações: `[texto](ajuda:agenda/criar-marcacao#cliente-novo)` e `[texto](rota:agenda.index)`. Quem não tem acesso vê só o texto.
- Valores da loja: `{{loja:prazo-cancelamento}}` e `{{loja:validade-creditos}}`. Nunca escrever à mão um número que a loja pode mudar; para outro valor, juntá-lo em `HelpCenter::withStoreValues()`.
- Print: `![descrição](print:nova-marcacao "legenda")`, sozinho na linha.

## Ilustrações (página do tema)
- Cada artigo indica a sua no índice: `'ilustracao' => 'agenda-criar'`. Sem ela, aparece o ícone do tema.
- São SVG em `resources/views/ajuda/ilustracoes/<nome>.blade.php`, desenhados sobre uma base comum (`base-agenda`, 320×180). Para uma nova, copiar a mais parecida e mudar só a «cena».
- Cores só com as classes `ai-*` de `ajuda.css`: seguem a cor do tema e o modo escuro. Sem texto nem dados: só barras e formas, para não ficarem desatualizadas.

## Manter atualizado
- `php artisan ajuda:rever <ficheiros alterados>` lista os artigos e prints a rever. Depois de rever, atualizar `revisto_em`.
- `HelpContentTest` falha quando um nome do ecrã deixa de existir, há uma página nova no menu sem artigo, ou falta uma ligação ou imagem.
- Mudança de regra sem mudança de nomes não falha nos testes: é preciso ler o artigo.

## «Este artigo foi útil?»
- Um voto por pessoa e artigo em `help_article_votes`; votar outra vez substitui. Com «Não», aparece um comentário opcional.
- `php artisan ajuda:votos` mostra os votos e comentários desde `revisto_em`. Ao rever um artigo e mudar essa data, a contagem recomeça.

## Prints
Ver `scripts/ajuda-prints/README.md`. Loja fictícia, data parada, imagem em `public/template/img/ajuda/<nome>.webp` e posição dos números em `resources/ajuda/prints/<nome>.json`. O git ignora `public/images`: não usar.
