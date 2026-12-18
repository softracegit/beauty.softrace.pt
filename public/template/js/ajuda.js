/**
 * Área de Ajuda: pesquisa (página e painel) e painel lateral «?».
 * A pesquisa corre no browser, sobre um índice que o servidor já filtrou pelo perfil.
 */
(function() {
    'use strict';

    var config = window.CrmAjuda || {};
    var AJAX = { headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' };
    var VAZIAS = ['a', 'o', 'as', 'os', 'e', 'um', 'uma', 'de', 'do', 'da', 'dos', 'das', 'em', 'no', 'na', 'nos', 'nas',
        'que', 'para', 'por', 'com', 'se', 'ao', 'eu', 'me', 'como', 'faco', 'fazer', 'posso', 'quero', 'onde', 'porque', 'qual', 'isto', 'nao'];

    /* ---------- Pesquisa ---------- */

    function normalizar(texto) {
        return String(texto || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
    }

    function palavras(texto) {
        return normalizar(texto).split(/[^a-z0-9]+/).filter(Boolean);
    }

    /** Plural simples: «marcações» → «marcacao», «serviços» → «servico». */
    function raiz(palavra) {
        if (palavra.length > 4 && /(coes|soes)$/.test(palavra)) return palavra.slice(0, -3) + 'ao';
        return palavra.length > 3 && palavra.slice(-1) === 's' ? palavra.slice(0, -1) : palavra;
    }

    function termos(pergunta) {
        var todas = palavras(pergunta).map(raiz);
        var uteis = todas.filter(function(p) { return VAZIAS.indexOf(p) === -1; });
        return uteis.length ? uteis : todas;
    }

    function contem(lista, termo) {
        return lista.some(function(p) { return p.indexOf(termo) === 0; });
    }

    var indice = null;

    function carregarIndice() {
        if (!indice) {
            indice = fetch(config.pesquisaUrl, AJAX).then(function(r) {
                if (!r.ok) throw new Error('HTTP ' + r.status);
                return r.json();
            }).then(function(dados) {
                var artigos = (dados.artigos || []).map(function(a) {
                    a._titulo = palavras(a.titulo).map(raiz);
                    a._sinonimos = palavras(a.sinonimos.join(' ')).map(raiz);
                    a.seccoes.forEach(function(s) {
                        s._titulo = palavras(s.titulo).map(raiz);
                        s._texto = palavras(s.texto).map(raiz);
                    });
                    return a;
                });
                return { artigos: artigos, maisPesquisados: dados.mais_pesquisados || [] };
            }).catch(function(erro) {
                indice = null;
                throw erro;
            });
        }
        return indice;
    }

    /** Todos os termos têm de existir no artigo; o resultado abre na secção que melhor responde. */
    function pesquisar(artigos, pergunta) {
        var ts = termos(pergunta);
        if (!ts.length) return [];

        return artigos.map(function(a) {
            var pontos = 0;
            var encontrouTudo = ts.every(function(t) {
                var p = 0;
                if (contem(a._titulo, t)) p += 10;
                if (contem(a._sinonimos, t)) p += 6;
                a.seccoes.forEach(function(s) {
                    if (contem(s._titulo, t)) p += 4;
                    if (contem(s._texto, t)) p += 1;
                });
                pontos += p;
                return p > 0;
            });
            if (!encontrouTudo) return null;

            var melhor = null;
            var melhorPontos = 0;
            a.seccoes.forEach(function(s) {
                var p = ts.reduce(function(soma, t) {
                    return soma + (contem(s._titulo, t) ? 3 : 0) + (contem(s._texto, t) ? 1 : 0);
                }, 0);
                if (p > melhorPontos) { melhor = s; melhorPontos = p; }
            });
            return { artigo: a, seccao: melhor, pontos: pontos, termos: ts };
        }).filter(Boolean).sort(function(x, y) { return y.pontos - x.pontos; }).slice(0, 8);
    }

    /** Da frase que melhor responde em diante, até cerca de 160 letras. */
    function excerto(resultado) {
        var s = resultado.seccao;
        if (!s) return resultado.artigo.resumo;
        var frases = s.texto.match(/[^.!?]+[.!?]*/g) || [s.texto];
        var melhor = 0;
        var max = -1;
        frases.forEach(function(f, i) {
            var ps = palavras(f).map(raiz);
            var n = resultado.termos.filter(function(t) { return contem(ps, t); }).length;
            if (n > max) { max = n; melhor = i; }
        });
        var texto = frases.slice(melhor).join('').trim();
        return texto.length > 160 ? texto.slice(0, 157).replace(/\s+\S*$/, '') + '…' : texto;
    }

    function elemento(tag, classe, texto) {
        var el = document.createElement(tag);
        if (classe) el.className = classe;
        if (texto) el.textContent = texto;
        return el;
    }

    /** Escreve o texto com as palavras pesquisadas em <mark>. Só nós de texto: nunca HTML do índice. */
    function realcar(el, texto, ts) {
        texto.normalize('NFC').split(/([\p{L}\p{N}]+)/u).forEach(function(parte, i) {
            if (!parte) return;
            var limpa = normalizar(parte);
            var termo = i % 2 && ts.filter(function(t) { return limpa.indexOf(t) === 0 || raiz(limpa).indexOf(t) === 0; })
                .sort(function(a, b) { return b.length - a.length; })[0];
            if (!termo) {
                el.appendChild(document.createTextNode(parte));
                return;
            }
            // «marcações» para «marcação»: o plural não começa pelo termo, por isso realça-se a palavra toda.
            var fim = limpa.indexOf(termo) === 0 && limpa.length === parte.length ? termo.length : parte.length;
            el.appendChild(elemento('mark', '', parte.slice(0, fim)));
            if (fim < parte.length) el.appendChild(document.createTextNode(parte.slice(fim)));
        });
        return el;
    }

    /** Antes de escrever: os artigos mais pesquisados. */
    function mostrarMaisPesquisados(caixa, artigos) {
        caixa.textContent = '';
        caixa.appendChild(elemento('p', 'ajuda-resultados__titulo', 'Mais pesquisados'));
        var lista = elemento('ul', 'ajuda-lista');
        artigos.forEach(function(artigo) {
            var li = elemento('li');
            var a = elemento('a');
            a.href = artigo.url;
            a.appendChild(elemento('strong', '', artigo.titulo));
            a.appendChild(elemento('small', '', artigo.resumo));
            li.appendChild(a);
            lista.appendChild(li);
        });
        caixa.appendChild(lista);
    }

    function mostrarResultados(caixa, resultados) {
        caixa.textContent = '';
        if (!resultados.length) {
            caixa.appendChild(elemento('p', 'ajuda-vazio', 'Sem resultados. Experimente outra palavra.'));
            return;
        }
        var lista = elemento('ul', 'ajuda-lista');
        resultados.forEach(function(r) {
            var temSeccao = r.seccao && r.seccao.id;
            var li = elemento('li');
            var a = elemento('a');
            a.href = r.artigo.url + (temSeccao ? '#' + r.seccao.id : '');
            a.appendChild(realcar(elemento('strong'), r.artigo.titulo, r.termos));
            a.appendChild(elemento('small', 'ajuda-resultado__onde', r.artigo.modulo + (temSeccao ? ' › ' + r.seccao.titulo : '')));
            a.appendChild(realcar(elemento('small'), excerto(r), r.termos));
            li.appendChild(a);
            lista.appendChild(li);
        });
        caixa.appendChild(lista);
    }

    /** Sugestões por cima do conteúdo: fecham ao clicar fora, ao sair com Tab, com Esc ou ao escolher uma. */
    function ligarPesquisa(zona) {
        var pesquisa = zona.querySelector('[data-ajuda-pesquisa]');
        if (!pesquisa) return null;
        var campo = pesquisa.querySelector('input');
        var caixa = pesquisa.querySelector('[data-ajuda-resultados]');
        var pedido = 0;

        function fechar() {
            pedido++; // ignora uma pesquisa ainda a caminho
            caixa.hidden = true;
        }

        function atualizar() {
            var pergunta = campo.value.trim();
            var meu = ++pedido;
            carregarIndice().then(function(dados) {
                if (meu !== pedido) return;
                if (pergunta.length >= 2) {
                    mostrarResultados(caixa, pesquisar(dados.artigos, pergunta));
                } else if (dados.maisPesquisados.length) {
                    mostrarMaisPesquisados(caixa, dados.maisPesquisados);
                } else {
                    fechar();
                    return;
                }
                caixa.scrollTop = 0;
                caixa.hidden = false;
            }).catch(function() {
                if (meu !== pedido || pergunta.length < 2) return;
                caixa.textContent = '';
                caixa.appendChild(elemento('p', 'ajuda-vazio', 'Não foi possível pesquisar. Verifique a ligação e tente de novo.'));
                caixa.hidden = false;
            });
        }

        campo.addEventListener('input', atualizar);
        // Ao entrar no campo: os mais pesquisados ou, se já tiver texto, os resultados.
        campo.addEventListener('focus', atualizar);
        // Depois de fechar com Esc, o campo continua focado: clicar nele volta a abrir.
        campo.addEventListener('click', function() { if (caixa.hidden) atualizar(); });
        campo.addEventListener('keydown', function(e) {
            if (e.key !== 'Enter') return;
            e.preventDefault();
            var primeiro = !caixa.hidden && caixa.querySelector('a');
            if (primeiro) primeiro.click();
        });
        pesquisa.addEventListener('keydown', function(e) {
            if (e.key !== 'Escape' || caixa.hidden) return;
            e.preventDefault();
            campo.focus();
            fechar();
        });
        pesquisa.addEventListener('focusout', function(e) {
            if (e.relatedTarget && !pesquisa.contains(e.relatedTarget)) fechar();
        });
        caixa.addEventListener('click', function(e) {
            if (e.target.closest('a')) fechar();
        });
        document.addEventListener('click', function(e) {
            if (!pesquisa.contains(e.target)) fechar();
        }, true);

        return {
            aberta: function() { return !caixa.hidden; },
            fechar: fechar,
            limpar: function() { campo.value = ''; fechar(); }
        };
    }

    /* ---------- Painel «?» ---------- */

    function ligarPainel(painel) {
        var conteudo = painel.querySelector('[data-ajuda-conteudo]');
        var corpo = painel.querySelector('.ajuda-painel__corpo');
        var voltar = painel.querySelector('[data-ajuda-voltar]');
        var abrir = painel.querySelector('[data-ajuda-abrir]');
        var ajudaUrl = abrir.href;
        var pesquisa = ligarPesquisa(painel);
        var origem = null;
        var pedido = 0;

        function carregar(url, ancora, eArtigo) {
            var meu = ++pedido;
            pesquisa.limpar();
            conteudo.textContent = 'A carregar…';
            voltar.hidden = !eArtigo;
            abrir.href = eArtigo ? url + (ancora ? '#' + ancora : '') : ajudaUrl;
            fetch(eArtigo ? url + '?painel=1' : url, AJAX).then(function(r) {
                if (!r.ok || r.redirected) throw new Error('HTTP ' + r.status);
                return r.text();
            }).then(function(html) {
                if (meu !== pedido) return;
                conteudo.innerHTML = html;
                corpo.scrollTop = 0;
                if (!painel.contains(document.activeElement)) painel.focus({ preventScroll: true });
                irPara(ancora);
            }).catch(function() {
                if (meu === pedido) conteudo.textContent = 'Não foi possível abrir a ajuda. Verifique a ligação e tente de novo.';
            });
        }

        function irPara(ancora) {
            var alvo = ancora && conteudo.querySelector('[id="' + ancora + '"]');
            if (alvo) corpo.scrollTop += alvo.getBoundingClientRect().top - corpo.getBoundingClientRect().top - 16;
        }

        function mostrar(botao) {
            origem = botao;
            painel.hidden = false;
            botao.setAttribute('aria-expanded', 'true');
            var artigo = botao.getAttribute('data-ajuda-painel');
            if (artigo) carregar(artigo, null, true);
            else carregar(painel.dataset.url, null, false);
            painel.focus({ preventScroll: true });
        }

        function fechar() {
            painel.hidden = true;
            if (origem) {
                origem.setAttribute('aria-expanded', 'false');
                origem.focus({ preventScroll: true });
            }
        }

        // Captura: alguns ecrãs param o clique antes de chegar ao documento.
        document.addEventListener('click', function(e) {
            var botao = e.target.closest && e.target.closest('[data-ajuda-painel]');
            if (!botao) return;
            e.preventDefault();
            if (!painel.hidden && origem === botao) fechar();
            else mostrar(botao);
        }, true);

        painel.querySelector('[data-ajuda-fechar]').addEventListener('click', fechar);
        voltar.addEventListener('click', function() { carregar(painel.dataset.url, null, false); });

        painel.addEventListener('click', function(e) {
            var link = e.target.closest('a');
            if (!link || link === abrir || e.ctrlKey || e.metaKey) return;
            var url = new URL(link.href, location.href);
            // Só /ajuda/<módulo>/<artigo> abre dentro do painel.
            var base = new URL(ajudaUrl).pathname.replace(/\/$/, '');
            if (url.origin !== location.origin || url.pathname.indexOf(base + '/') !== 0
                || url.pathname.slice(base.length + 1).split('/').length !== 2) return;
            e.preventDefault();
            carregar(url.origin + url.pathname, url.hash.slice(1), true);
        });

        // Captura: com o painel aberto, Esc fecha só o painel e nunca a janela da marcação por baixo.
        document.addEventListener('keydown', function(e) {
            if (painel.hidden || e.key !== 'Escape') return;
            e.preventDefault();
            e.stopPropagation();
            if (pesquisa.aberta()) pesquisa.fechar(); // primeiro as sugestões, depois o painel
            else fechar();
        }, true);
        // Atalhos do CRM (ex.: «/») não se aplicam enquanto se escreve no painel.
        painel.addEventListener('keydown', function(e) { e.stopPropagation(); });
        // O painel abre por cima da janela da marcação: sem isto, o Bootstrap devolvia o foco à janela.
        painel.addEventListener('focusin', function(e) { e.stopPropagation(); });
    }

    /* ---------- «Este artigo foi útil?» (página e painel) ---------- */

    function ligarVotos() {
        function enviar(zona, util, comentario) {
            var estado = zona.querySelector('.ajuda-voto__estado');
            var botoes = zona.querySelectorAll('[data-util], [type=submit]');
            var token = document.querySelector('meta[name="csrf-token"]');
            estado.textContent = '';
            botoes.forEach(function(b) { b.disabled = true; });
            return fetch(zona.dataset.ajudaVoto, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': token ? token.content : ''
                },
                body: JSON.stringify({ util: util, comentario: comentario || null })
            }).then(function(r) {
                if (!r.ok) throw new Error('HTTP ' + r.status);
                zona.querySelectorAll('[data-util]').forEach(function(b) {
                    b.setAttribute('aria-pressed', String((b.dataset.util === '1') === util));
                });
                return true;
            }).catch(function() {
                estado.textContent = 'Não foi possível guardar. Verifique a ligação e tente de novo.';
                return false;
            }).then(function(ok) {
                botoes.forEach(function(b) { b.disabled = false; });
                return ok;
            });
        }

        document.addEventListener('click', function(e) {
            var botao = e.target.closest && e.target.closest('[data-ajuda-voto] [data-util]');
            if (!botao) return;
            var zona = botao.closest('[data-ajuda-voto]');
            var util = botao.dataset.util === '1';
            enviar(zona, util).then(function(ok) {
                if (!ok) return;
                var form = zona.querySelector('form');
                form.hidden = util;
                zona.querySelector('.ajuda-voto__estado').textContent = util ? 'Obrigado pela resposta.' : 'Resposta guardada.';
                if (!util) form.querySelector('textarea').focus();
            });
        });

        document.addEventListener('submit', function(e) {
            var zona = e.target.closest('[data-ajuda-voto]');
            if (!zona) return;
            e.preventDefault();
            var campo = e.target.querySelector('textarea');
            enviar(zona, false, campo.value.trim()).then(function(ok) {
                if (!ok) return;
                campo.value = '';
                e.target.hidden = true;
                zona.querySelector('.ajuda-voto__estado').textContent = 'Obrigado. Vamos melhorar este artigo.';
            });
        });
    }

    /* ---------- Página do tema: assinala no menu o assunto que está à vista ---------- */

    function ligarSeccoes(menu) {
        var links = Array.prototype.slice.call(menu.querySelectorAll('a'));

        function assinalar(id) {
            links.forEach(function(a) {
                if (a.hash === '#' + id) a.setAttribute('aria-current', 'true');
                else a.removeAttribute('aria-current');
            });
        }

        links.forEach(function(a) {
            a.addEventListener('click', function() { assinalar(a.hash.slice(1)); });
        });
        assinalar((location.hash || links[0].hash).slice(1));

        if (!('IntersectionObserver' in window)) return;
        var observador = new IntersectionObserver(function(entradas) {
            entradas.forEach(function(e) { if (e.isIntersecting) assinalar(e.target.id); });
        }, { rootMargin: '-20% 0px -70% 0px' });
        links.forEach(function(a) {
            var alvo = document.getElementById(a.hash.slice(1));
            if (alvo) observador.observe(alvo);
        });
    }

    document.addEventListener('DOMContentLoaded', function() {
        var seccoes = document.querySelector('[data-ajuda-seccoes]');
        if (seccoes) ligarSeccoes(seccoes);
        var pagina = document.querySelector('.ajuda-pagina');
        var painel = document.getElementById('ajudaPainel');
        if (pagina) ligarPesquisa(pagina);
        ligarVotos();
        if (painel) ligarPainel(painel);
    });
})();
