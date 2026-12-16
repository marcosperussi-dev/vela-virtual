/* Vela Virtual — popups, formulário, rezar, busca e compartilhamento */
(function () {
    'use strict';

    var wrap = document.getElementById('vv-wrap');
    if (!wrap || typeof VV === 'undefined') {
        return;
    }

    var overlayForm = document.getElementById('vv-overlay-form');
    var overlayDetalhe = document.getElementById('vv-overlay-detalhe');
    var detalheConteudo = document.getElementById('vv-detalhe-conteudo');
    var mural = document.getElementById('vv-mural');
    var toast = document.getElementById('vv-toast');
    var toastTimer = null;
    var buscaAtual = '';

    function mostrarToast(msg) {
        toast.textContent = msg;
        toast.hidden = false;
        if (toastTimer) {
            clearTimeout(toastTimer);
        }
        toastTimer = setTimeout(function () { toast.hidden = true; }, 3200);
    }

    /* Trava a rolagem do fundo de um jeito que funciona no iPhone:
       so overflow:hidden no body nao segura o Safari do iOS. */
    var scrollSalvo = null;
    function travarScroll() {
        if (scrollSalvo !== null) {
            return;
        }
        scrollSalvo = window.scrollY || document.documentElement.scrollTop || 0;
        document.documentElement.classList.add('vv-modal-aberto');
        document.body.classList.add('vv-modal-aberto');
        var estilo = document.body.style;
        estilo.position = 'fixed';
        estilo.top = (-scrollSalvo) + 'px';
        estilo.left = '0';
        estilo.right = '0';
        estilo.width = '100%';
        estilo.overflow = 'hidden';
    }

    function destravarScroll() {
        if (scrollSalvo === null) {
            return;
        }
        var y = scrollSalvo;
        scrollSalvo = null;
        document.documentElement.classList.remove('vv-modal-aberto');
        document.body.classList.remove('vv-modal-aberto');
        var estilo = document.body.style;
        estilo.position = '';
        estilo.top = '';
        estilo.left = '';
        estilo.right = '';
        estilo.width = '';
        estilo.overflow = '';
        window.scrollTo(0, y);
    }

    function abrir(overlay) {
        overlay.hidden = false;
        travarScroll();
        overlay.scrollTop = 0;
    }

    function fechar(overlay) {
        overlay.hidden = true;
        if (overlayForm.hidden && overlayDetalhe.hidden) {
            destravarScroll();
        }
    }

    function fecharTodos() {
        fechar(overlayForm);
        fechar(overlayDetalhe);
    }

    function ajax(acao, dados) {
        var corpo = new URLSearchParams();
        corpo.append('action', acao);
        corpo.append('nonce', VV.nonce);
        Object.keys(dados || {}).forEach(function (chave) {
            corpo.append(chave, dados[chave]);
        });
        return fetch(VV.ajax, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
            body: corpo.toString()
        }).then(function (resp) { return resp.json(); });
    }

    function atualizarTotal(total) {
        var el = document.getElementById('vv-total');
        if (el && typeof total === 'number') {
            el.textContent = total.toLocaleString('pt-BR');
        }
    }

    function marcarRezei() {
        wrap.querySelectorAll('[data-vv-rezar]').forEach(function (btn) {
            var id = btn.getAttribute('data-vv-rezar');
            if (localStorage.getItem('vv_rezei_' + id)) {
                btn.classList.add('vv-rezei');
                btn.innerHTML = btn.innerHTML.replace('† Rezar', '† Rezei');
            }
        });
    }

    function abrirDetalhe(token) {
        ajax('vv_detalhe', { token: token }).then(function (resp) {
            if (resp && resp.success) {
                detalheConteudo.innerHTML = resp.data.detalhe;
                abrir(overlayDetalhe);
                marcarRezei();
            } else {
                mostrarToast('Vela não encontrada.');
            }
        }).catch(function () {
            mostrarToast('Não foi possível abrir a vela agora.');
        });
    }

    function carregarMural(pagina) {
        ajax('vv_mural', { pagina: pagina, busca: buscaAtual }).then(function (resp) {
            if (resp && resp.success) {
                mural.innerHTML = resp.data.mural;
                atualizarTotal(resp.data.total);
                marcarRezei();
            }
        }).catch(function () {
            mostrarToast('Não foi possível carregar o mural agora.');
        });
    }

    /* Cliques delegados (funciona também no conteúdo carregado via AJAX) */
    wrap.addEventListener('click', function (ev) {
        var alvo = ev.target.closest('[data-vv-abrir-form],[data-vv-fechar],[data-vv-detalhe],[data-vv-rezar],[data-vv-pagina],[data-vv-copiar]');
        if (!alvo) {
            if (ev.target === overlayForm || ev.target === overlayDetalhe) {
                fecharTodos();
            }
            return;
        }

        if (alvo.hasAttribute('data-vv-abrir-form')) {
            abrir(overlayForm);
        } else if (alvo.hasAttribute('data-vv-fechar')) {
            fecharTodos();
        } else if (alvo.hasAttribute('data-vv-detalhe')) {
            abrirDetalhe(alvo.getAttribute('data-vv-detalhe'));
        } else if (alvo.hasAttribute('data-vv-pagina')) {
            carregarMural(parseInt(alvo.getAttribute('data-vv-pagina'), 10) || 1);
            wrap.scrollIntoView({ behavior: 'smooth', block: 'start' });
        } else if (alvo.hasAttribute('data-vv-copiar')) {
            var link = alvo.getAttribute('data-vv-copiar');
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(link).then(function () {
                    mostrarToast('Link da vela copiado!');
                }, function () {
                    mostrarToast(link);
                });
            } else {
                mostrarToast(link);
            }
        } else if (alvo.hasAttribute('data-vv-rezar')) {
            var id = alvo.getAttribute('data-vv-rezar');
            if (localStorage.getItem('vv_rezei_' + id)) {
                mostrarToast('Você já rezou por esta vela. Obrigado!');
                return;
            }
            alvo.disabled = true;
            ajax('vv_rezar', { id: id }).then(function (resp) {
                alvo.disabled = false;
                if (resp && resp.success) {
                    localStorage.setItem('vv_rezei_' + id, '1');
                    wrap.querySelectorAll('[data-vv-rezar="' + id + '"]').forEach(function (btn) {
                        var span = btn.querySelector('span');
                        if (span) {
                            span.textContent = resp.data.rezas;
                        }
                        btn.classList.add('vv-rezei');
                        btn.innerHTML = btn.innerHTML.replace('† Rezar', '† Rezei');
                    });
                    mostrarToast('Obrigado pela sua oração!');
                }
            }).catch(function () {
                alvo.disabled = false;
            });
        }
    });

    document.addEventListener('keydown', function (ev) {
        if (ev.key === 'Escape') {
            fecharTodos();
        }
    });

    /* No celular, ao tocar num campo, rola o popup para o campo ficar
       acima do teclado (so no foco, sem brigar com a rolagem da pessoa) */
    var ehToque = window.matchMedia && window.matchMedia('(pointer: coarse)').matches;
    if (ehToque) {
        [overlayForm, overlayDetalhe].forEach(function (overlay) {
            overlay.addEventListener('focusin', function (ev) {
                var campo = ev.target;
                if (!campo.matches || !campo.matches('input, textarea, select')) {
                    return;
                }
                setTimeout(function () {
                    if (document.activeElement === campo && !overlay.hidden) {
                        campo.scrollIntoView({ block: 'center', behavior: 'smooth' });
                    }
                }, 350);
            });
        });
    }

    /* Busca */
    var inputBusca = document.getElementById('vv-busca-input');
    var btnBusca = document.getElementById('vv-busca-btn');
    function buscar() {
        buscaAtual = inputBusca.value.trim();
        carregarMural(1);
    }
    if (btnBusca) {
        btnBusca.addEventListener('click', buscar);
    }
    if (inputBusca) {
        inputBusca.addEventListener('keydown', function (ev) {
            if (ev.key === 'Enter') {
                ev.preventDefault();
                buscar();
            }
        });
    }

    /* Formulário */
    var intencao = document.getElementById('vv-f-intencao');
    var contador = document.getElementById('vv-f-count');
    if (intencao && contador) {
        intencao.addEventListener('input', function () {
            contador.textContent = intencao.value.length;
        });
    }

    /* WhatsApp: aceita colar com +55 e ate com o 55 duplicado
       (ex.: +55 55 17 99999-9999), corrigindo para DDD + numero.
       So tira o codigo do pais quando o total passa de 11 digitos,
       para nao quebrar numero legitimo com DDD 55. */
    function normalizarWhats(valor) {
        var d = String(valor || '').replace(/\D/g, '');
        if (d.indexOf('00') === 0 && d.length > 12) {
            d = d.slice(2);
        }
        if (d.length > 11 && d.charAt(0) === '0') {
            d = d.replace(/^0+/, '');
        }
        while (d.length > 11 && d.indexOf('55') === 0) {
            d = d.slice(2);
        }
        return d.slice(0, 11);
    }

    /* Máscara simples de WhatsApp: (17) 99999-9999 */
    var campoWhats = document.getElementById('vv-f-whatsapp');
    if (campoWhats) {
        campoWhats.addEventListener('input', function () {
            var d = normalizarWhats(campoWhats.value);
            var formatado = d;
            if (d.length > 6) {
                formatado = '(' + d.slice(0, 2) + ') ' + d.slice(2, d.length - 4) + '-' + d.slice(d.length - 4);
            } else if (d.length > 2) {
                formatado = '(' + d.slice(0, 2) + ') ' + d.slice(2);
            } else if (d.length > 0) {
                formatado = '(' + d;
            }
            campoWhats.value = formatado;
        });
    }

    /* Estado primeiro: ao escolher, carrega as cidades oficiais (IBGE) */
    var campoEstado = document.getElementById('vv-f-estado');
    var campoCidade = document.getElementById('vv-f-cidade');
    var caixaCidades = document.getElementById('vv-cidades-lista');
    var cidadesDoEstado = [];
    var cidadeAtiva = -1;

    function normalizarTexto(s) {
        return s.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').trim();
    }

    /* Filtro sem acento: quem comeca com o texto vem primeiro */
    function filtrarCidades(lista, termo) {
        var t = normalizarTexto(termo || '');
        if (!t) {
            return lista.slice(0, 10);
        }
        var comeca = [];
        var contem = [];
        lista.forEach(function (nome) {
            var n = normalizarTexto(nome);
            if (n.indexOf(t) === 0) {
                comeca.push(nome);
            } else if (n.indexOf(t) !== -1) {
                contem.push(nome);
            }
        });
        return comeca.concat(contem).slice(0, 10);
    }

    function fecharListaCidades() {
        cidadeAtiva = -1;
        if (caixaCidades) {
            caixaCidades.hidden = true;
            caixaCidades.innerHTML = '';
        }
        if (campoCidade) {
            campoCidade.setAttribute('aria-expanded', 'false');
        }
    }

    /* Lista tocavel de cidades (o datalist nao funciona direito no Safari do iPhone) */
    function mostrarCidades() {
        if (!campoCidade || !caixaCidades || !cidadesDoEstado.length) {
            fecharListaCidades();
            return;
        }
        var termo = campoCidade.value.trim();
        var achadas = filtrarCidades(cidadesDoEstado, termo);
        cidadeAtiva = -1;
        if (!achadas.length) {
            caixaCidades.innerHTML = '<div class="vv-cidades-vazio">Nenhuma cidade encontrada. Confira a escrita ou escolha outra da lista.</div>';
        } else {
            caixaCidades.innerHTML = achadas.map(function (nome) {
                var seguro = nome.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/"/g, '&quot;');
                return '<button type="button" class="vv-cidade-opcao" role="option" data-cidade="' + seguro + '">' + seguro + '</button>';
            }).join('');
        }
        caixaCidades.hidden = false;
        campoCidade.setAttribute('aria-expanded', 'true');
    }

    function escolherCidade(nome) {
        campoCidade.value = nome;
        fecharListaCidades();
        campoCidade.blur(); /* fecha o teclado no iPhone e libera a rolagem */
    }

    if (campoEstado && campoCidade && caixaCidades) {
        caixaCidades.addEventListener('click', function (ev) {
            var opcao = ev.target.closest('[data-cidade]');
            if (opcao) {
                escolherCidade(opcao.getAttribute('data-cidade'));
            }
        });

        campoCidade.addEventListener('focus', mostrarCidades);
        campoCidade.addEventListener('input', mostrarCidades);
        campoCidade.addEventListener('keydown', function (ev) {
            var opcoes = caixaCidades.querySelectorAll('[data-cidade]');
            if (ev.key === 'Escape' && !caixaCidades.hidden) {
                ev.stopPropagation();
                fecharListaCidades();
            } else if (ev.key === 'ArrowDown' || ev.key === 'ArrowUp') {
                if (!opcoes.length) { return; }
                ev.preventDefault();
                cidadeAtiva += (ev.key === 'ArrowDown' ? 1 : -1);
                if (cidadeAtiva < 0) { cidadeAtiva = opcoes.length - 1; }
                if (cidadeAtiva >= opcoes.length) { cidadeAtiva = 0; }
                opcoes.forEach(function (op, i) {
                    op.classList.toggle('vv-cidade-ativa', i === cidadeAtiva);
                });
            } else if (ev.key === 'Enter' && cidadeAtiva >= 0 && opcoes[cidadeAtiva]) {
                ev.preventDefault();
                escolherCidade(opcoes[cidadeAtiva].getAttribute('data-cidade'));
            }
        });

        /* Toque fora da cidade fecha a lista */
        document.addEventListener('pointerdown', function (ev) {
            var caixa = campoCidade.closest('.vv-campo-cidade');
            if (caixa && !caixa.contains(ev.target)) {
                fecharListaCidades();
            }
        });

        campoEstado.addEventListener('change', function () {
            var uf = campoEstado.value;
            campoCidade.value = '';
            cidadesDoEstado = [];
            fecharListaCidades();
            if (!uf) {
                campoCidade.disabled = true;
                campoCidade.placeholder = 'Selecione o estado primeiro';
                return;
            }
            campoCidade.disabled = true;
            campoCidade.placeholder = 'Carregando cidades…';
            ajax('vv_cidades', { uf: uf }).then(function (resp) {
                campoCidade.disabled = false;
                if (resp && resp.success && resp.data.cidades && resp.data.cidades.length) {
                    cidadesDoEstado = resp.data.cidades;
                    campoCidade.placeholder = 'Digite e toque na cidade da lista';
                } else {
                    campoCidade.placeholder = 'Sua cidade';
                }
                campoCidade.focus();
            }).catch(function () {
                campoCidade.disabled = false;
                campoCidade.placeholder = 'Sua cidade';
            });
        });
    }

    var btnEnviar = document.getElementById('vv-f-enviar');
    var caixaErro = document.getElementById('vv-form-erro');

    /* Ao marcar um aceite, remove o destaque de erro dele */
    [['vv-f-privacidade', 'vv-check-privacidade'], ['vv-f-lgpd', 'vv-check-lgpd']].forEach(function (par) {
        var check = document.getElementById(par[0]);
        var caixa = document.getElementById(par[1]);
        if (check && caixa) {
            check.addEventListener('change', function () {
                if (check.checked) {
                    caixa.classList.remove('vv-check-erro');
                }
            });
        }
    });

    function erroForm(msg) {
        caixaErro.textContent = msg;
        caixaErro.hidden = false;
        caixaErro.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }

    if (btnEnviar) {
        btnEnviar.addEventListener('click', function () {
            caixaErro.hidden = true;

            var quem = document.getElementById('vv-f-quem').value.trim();
            var para = document.getElementById('vv-f-para').value.trim();
            var texto = intencao.value.trim();
            var cidade = document.getElementById('vv-f-cidade').value.trim();
            var estado = document.getElementById('vv-f-estado').value;
            var paroquia = document.getElementById('vv-f-paroquia').value.trim();
            var email = document.getElementById('vv-f-email').value.trim();
            var whats = normalizarWhats(campoWhats.value);
            var muralPublico = document.getElementById('vv-f-mural').checked;
            var aceitePrivacidade = document.getElementById('vv-f-privacidade').checked;
            var aceiteLgpd = document.getElementById('vv-f-lgpd').checked;
            var honeypot = document.getElementById('vv-f-site').value;

            if (quem.length < 2) { erroForm('Informe o seu nome.'); return; }
            if (para.length < 2) { erroForm('Informe o nome de quem recebe a vela.'); return; }
            if (texto.length < 3) { erroForm('Escreva a sua intenção.'); return; }
            if (cidade.length < 2) { erroForm('Informe a sua cidade.'); return; }
            if (!estado) { erroForm('Selecione o seu estado.'); return; }
            if (cidadesDoEstado.length) {
                var cidadeOficial = null;
                cidadesDoEstado.forEach(function (nome) {
                    if (normalizarTexto(nome) === normalizarTexto(cidade)) {
                        cidadeOficial = nome;
                    }
                });
                if (!cidadeOficial) {
                    erroForm('Toque na sua cidade na lista do estado escolhido.');
                    campoCidade.focus();
                    mostrarCidades();
                    return;
                }
                cidade = cidadeOficial; /* grava a grafia oficial do IBGE */
                campoCidade.value = cidadeOficial;
            }
            fecharListaCidades();
            if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) { erroForm('Informe um e-mail válido.'); return; }
            if (whats.length < 10 || whats.length > 11) { erroForm('Informe um WhatsApp válido com DDD.'); return; }

            /* Aceites obrigatórios: não submete, destaca e avisa */
            var caixaPrivacidade = document.getElementById('vv-check-privacidade');
            var caixaLgpd = document.getElementById('vv-check-lgpd');
            caixaPrivacidade.classList.toggle('vv-check-erro', !aceitePrivacidade);
            caixaLgpd.classList.toggle('vv-check-erro', !aceiteLgpd);
            if (!aceitePrivacidade || !aceiteLgpd) {
                erroForm('Seleção obrigatória: para acender a vela, é preciso marcar o aceite da Política de Privacidade e o concordo com o uso das informações (LGPD).');
                (aceitePrivacidade ? caixaLgpd : caixaPrivacidade).scrollIntoView({ behavior: 'smooth', block: 'center' });
                return;
            }

            btnEnviar.disabled = true;
            btnEnviar.textContent = 'Acendendo…';

            ajax('vv_acender', {
                quem: quem,
                para: para,
                intencao: texto,
                cidade: cidade,
                estado: estado,
                paroquia: paroquia,
                email: email,
                whatsapp: whats,
                mural: muralPublico ? 1 : 0,
                aceite_privacidade: aceitePrivacidade ? 1 : 0,
                aceite_lgpd: aceiteLgpd ? 1 : 0,
                site: honeypot
            }).then(function (resp) {
                btnEnviar.disabled = false;
                btnEnviar.textContent = 'Acender minha vela';
                if (resp && resp.success) {
                    fechar(overlayForm);
                    if (resp.data.mural) {
                        mural.innerHTML = resp.data.mural;
                    }
                    atualizarTotal(resp.data.total);
                    if (resp.data.detalhe) {
                        detalheConteudo.innerHTML = resp.data.detalhe;
                        abrir(overlayDetalhe);
                    }
                    marcarRezei();
                    mostrarToast(resp.data.mensagem || 'Sua vela foi acesa!');
                    /* Limpa o formulário para a próxima vela */
                    ['vv-f-quem', 'vv-f-para', 'vv-f-intencao', 'vv-f-cidade', 'vv-f-paroquia', 'vv-f-email', 'vv-f-whatsapp'].forEach(function (idCampo) {
                        document.getElementById(idCampo).value = '';
                    });
                    document.getElementById('vv-f-estado').value = '';
                    cidadesDoEstado = [];
                    fecharListaCidades();
                    if (campoCidade) {
                        campoCidade.disabled = true;
                        campoCidade.placeholder = 'Selecione o estado primeiro';
                    }
                    if (contador) { contador.textContent = '0'; }
                    document.getElementById('vv-f-privacidade').checked = false;
                    document.getElementById('vv-f-lgpd').checked = false;
                } else {
                    erroForm((resp && resp.data && resp.data.mensagem) || 'Não foi possível acender a vela agora. Tente novamente.');
                }
            }).catch(function () {
                btnEnviar.disabled = false;
                btnEnviar.textContent = 'Acender minha vela';
                erroForm('Não foi possível acender a vela agora. Tente novamente.');
            });
        });
    }

    /* Link compartilhado (?vela=TOKEN): abre o popup da vela */
    var params = new URLSearchParams(window.location.search);
    var token = params.get('vela');
    if (token) {
        abrirDetalhe(token);
    }

    marcarRezei();
})();
