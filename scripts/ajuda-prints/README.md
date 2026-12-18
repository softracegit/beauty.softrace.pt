# Prints da ajuda

Uma receita por print, numa loja fictícia e com a data parada: correr duas vezes dá a mesma imagem. **Nunca usar a BD do CRM nem dados de clientes.**

Correr numa cópia do projeto com um `.env` próprio: `APP_ENV=local`, `APP_URL=http://127.0.0.1:8123`, `DB_CONNECTION=sqlite`, `DB_DATABASE=<ficheiro de demonstração>`, `SESSION_DRIVER=file`, `MAIL_MAILER=log`.

```
pip install playwright pillow
npm i @fontsource-variable/plus-jakarta-sans fullcalendar-scheduler@6.1.15 @fullcalendar/core@6.1.15 intl-tel-input@23.8.1 flatpickr@4.6.13
php artisan migrate:fresh --force && php scripts/ajuda-prints/seed.php
PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8123 -t public scripts/ajuda-prints/servidor.php
AJUDA_NODE_MODULES=<pasta node_modules> python3 scripts/ajuda-prints/prints.py            # diz o que mudou
AJUDA_NODE_MODULES=<pasta node_modules> python3 scripts/ajuda-prints/prints.py --gravar   # substitui as imagens
```

- Sem `--gravar`, deixa o antes e o depois em `/tmp/ajuda-prints` (mudar com `--saida`).
- Novo print: escrever a função em `prints.py` e juntá-la a `RECEITAS`. Recortar só a zona de que o texto fala.
- Outra data: `AJUDA_AGORA="2027-01-11 10:00"`, igual no seed, no servidor e nos prints.
- Contas: `admin`, `rececao`, `ana`, `rui` e `sofia` `@exemplo.pt`, palavra-passe `demo-local`.
