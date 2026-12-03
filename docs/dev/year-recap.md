# Year Recap

- Rotas: `year-recap.show` (GET `/year-recap`, `?demo=1` para dados de demonstração), `year-recap.seen` (POST, marca o aviso como visto).
- Controller: `YearRecapController`; views em `resources/views/year-recap/`; configuração em `config/year-recap.php`.
- Tema único **Bombom** (os temas Nocturne/Aurora/Lava foram removidos).
- Dados por perfil: técnica vê os seus números (somando todas as lojas onde trabalhou); admin vê o total da marca. Prestadoras não têm o slide de faturação.
- Slide de canais (agenda vs booking) conta desde 2026-08-01 (`canais_desde`), com a mesma regra de origem do CRM.
- Aviso de novidade: modal mostrado uma vez por utilizador + ícone com gradiente no menu lateral (`App\Support\YearRecapAnnouncement`). `YEAR_RECAP_ANNOUNCE_YEAR=0` no `.env` esconde aviso e ícone.
- Partilha de cada slide como imagem (modern-screenshot); confetti só no último slide; os botões não entram na imagem.
- Respeita o modo posto (teste em `tests/Feature/YearRecap`).
