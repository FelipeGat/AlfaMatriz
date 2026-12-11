/*
 * Room (ex-AlfaRoom), a sala no navegador (10/12/2026). A mesma para quem
 * atende e para o cliente: entra com o passe que o Matriz dá, mostra quem está
 * na sala, liga e desliga microfone, câmera e tela, e leva o chat.
 *
 * Segunda rodada (dono, 10/12/2026: "quando a pessoa aceita o convite não dá
 * para saber se já entrou ou não"):
 * - presença: a cada 20 s o navegador diz ao Matriz "continuo aqui", e ao sair
 *   diz "saí". É daí que a lista de Salas e o aviso no sino sabem quem está.
 * - antes de entrar, o cliente vê a própria câmera, o nível do microfone e se
 *   quem atende já está na sala; dentro, sem ninguém da Alfa, vê o
 *   "aguardando" e o recado ("já vou").
 * - dentro: aviso e som de quem entrou e saiu, destaque em quem fala, ícone de
 *   microfone fechado, "Reconectando…".
 * - chat: passa pela própria sala (LiveKit, canal de dados) e não fica
 *   guardado em lugar nenhum (dono: "some ao fim").
 *
 * Arquivo estático, e não do Vite, de propósito: carrega só nas páginas de
 * sala, junto com o livekit-client (public/js/livekit-client-*.umd.js,
 * conferido contra o pacote do npm), sem pesar no resto do sistema.
 *
 * Os quadros de vídeo são montados à mão (e não pelo Alpine) porque o vídeo é
 * um elemento vivo que o LiveKit liga e desliga: refazer o HTML a cada mudança
 * cortaria a imagem. O Alpine cuida dos botões, da fase, das pessoas e do chat.
 */
(function () {
    'use strict';

    var SINAL_A_CADA = 20000;
    var LIMITE_DA_MENSAGEM = 1000;

    function iniciais(nome) {
        // Só palavras que começam com letra: "Maria (teste)" vira "M", e não "M(".
        var palavras = (nome || '').trim().split(/\s+/).filter(function (p) { return /^\p{L}/u.test(p); });
        return (palavras.slice(0, 2).map(function (p) { return p[0]; }).join('') || '?').toUpperCase();
    }

    function ehConvidado(p) {
        try { return !!JSON.parse(p.metadata || '{}').convidado; } catch (e) { return false; }
    }

    function primeiroNome(nome) {
        return (nome || '').trim().split(/\s+/)[0] || nome;
    }

    function hora() {
        var d = new Date();
        return String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0');
    }

    function salaRoom(o) {
        var LK = window.LivekitClient;
        var sala = null;
        var chave = null;
        var sinalTimer = null;
        var estadoTimer = null;
        var previa = { audio: null, video: null };
        var medidor = null;
        var ctx = null;
        var seq = 0;

        // Celular e tablet: mostrar a tela não funciona no navegador deles.
        var toque = window.matchMedia && window.matchMedia('(pointer: coarse)').matches;

        return {
            fase: 'antes', // antes | entrando | dentro | fim
            erro: '',
            aviso: '',
            nome: o.nome || '',
            mic: o.mic !== false,
            cam: !!o.cam && !!o.video,
            video: !!o.video,
            tela: false,
            podeTela: !!(o.video && navigator.mediaDevices && navigator.mediaDevices.getDisplayMedia) && !toque,
            precisaSom: false,
            reconectando: false,
            pessoas: [],
            fimMotivo: '',
            acessoAberto: null,

            equipeDentro: null,
            recado: '',

            aba: o.convidado ? 'pessoas' : 'chat',
            mensagens: [],
            texto: '',
            naoLidas: 0,
            avisos: [],

            microfones: [],
            microfone: '',
            nivel: 0,

            confirmandoFim: false,
            msgConvite: '',

            init: function () {
                var self = this;
                window.addEventListener('pagehide', function () { self.sinal(true, true); if (sala) sala.disconnect(); });
                // O som só toca depois de um gesto na página: o primeiro clique ou tecla libera.
                var liberar = function () { self.somPronto(); };
                document.addEventListener('pointerdown', liberar, { once: true });
                document.addEventListener('keydown', liberar, { once: true });

                if (!LK) { this.erro = 'Não consegui carregar a chamada. Recarregue a página.'; return; }
                if (!window.isSecureContext) { this.erro = 'A chamada só funciona em endereço seguro (https).'; return; }

                this.$watch('fase', function (f) {
                    if (f === 'fim' && self.acessoAberto) self.aviso = 'O acesso remoto continua aberto: encerre na tela de Acesso remoto.';
                });
                this.$watch('aba', function (a) { if (a === 'chat') self.naoLidas = 0; });

                if (o.estado) { this.verEstado(); estadoTimer = setInterval(function () { self.verEstado(); }, 10000); }
                if (o.previa) this.ligarPrevia();
                if (o.entrarJa) this.entrar();
            },

            /* ---------- antes de entrar ---------- */

            /*
             * Antes de entrar, e também dentro enquanto o cliente espera sozinho: o "já vou" tem de
             * chegar em segundos, e o sinal de presença só passa a cada 20. Com a equipe dentro,
             * para: numa turma atrás do mesmo IP, a conta do limite de pedidos é de todos.
             */
            verEstado: async function () {
                var dentro = this.fase === 'dentro';
                if (this.fase === 'fim' || (dentro && this.equipeDentro !== false)) return;
                try {
                    var r = await fetch(o.estado, { headers: { 'Accept': 'application/json' } });
                    var d = await r.json();
                    if (d.aberta === false) { if (!dentro) this.erro = 'Esta chamada já terminou. Peça um link novo a quem te atende.'; return; }
                    // Dentro, quem diz se a equipe está é a própria chamada, não o servidor.
                    if (!dentro) this.equipeDentro = !!d.equipe_dentro;
                    this.recado = d.recado || '';
                } catch (e) { /* a próxima tentativa resolve */ }
            },

            ligarPrevia: async function () {
                try {
                    if (this.mic && !previa.audio) {
                        previa.audio = await LK.createLocalAudioTrack(this.microfone ? { deviceId: this.microfone } : {});
                        this.medir(previa.audio);
                    }
                    if (this.cam && !previa.video) {
                        previa.video = await LK.createLocalVideoTrack();
                        var v = previa.video.attach();
                        v.muted = true;
                        v.playsInline = true;
                        v.className = 'h-full w-full object-cover';
                        if (this.$refs.previa) this.$refs.previa.replaceChildren(v);
                    }
                    this.aviso = '';
                } catch (e) {
                    this.aviso = 'O navegador não liberou o microfone ou a câmera. Libere no cadeado ao lado do endereço.';
                }
                // Os nomes dos aparelhos só aparecem depois da permissão.
                try {
                    var lista = await LK.Room.getLocalDevices('audioinput');
                    this.microfones = lista.filter(function (d) { return d.deviceId && d.deviceId !== 'default' && d.deviceId !== 'communications'; })
                        .map(function (d, i) { return { id: d.deviceId, nome: d.label || ('Microfone ' + (i + 1)) }; });
                    if (!this.microfone && previa.audio) {
                        var usado = previa.audio.mediaStreamTrack.getSettings().deviceId;
                        if (usado) this.microfone = usado;
                    }
                } catch (e) { /* sem lista, fica o padrão */ }
            },

            pararPrevia: function (qual) {
                if ((!qual || qual === 'audio') && previa.audio) { previa.audio.stop(); previa.audio = null; this.pararMedidor(); }
                if ((!qual || qual === 'video') && previa.video) {
                    previa.video.detach().forEach(function (el) { el.remove(); });
                    previa.video.stop();
                    previa.video = null;
                }
            },

            trocarMicrofone: async function () {
                if (sala) {
                    try { await sala.switchActiveDevice('audioinput', this.microfone); } catch (e) { this.aviso = 'Não consegui trocar o microfone.'; }
                    return;
                }
                this.pararPrevia('audio');
                if (this.mic) this.ligarPrevia();
            },

            /** O nível do microfone na prévia: quatro tracinhos, "estamos te ouvindo". */
            medir: function (track) {
                var self = this;
                this.pararMedidor();
                var c = this.audio();
                if (!c) return;
                var fonte = c.createMediaStreamSource(new MediaStream([track.mediaStreamTrack]));
                var analisador = c.createAnalyser();
                analisador.fftSize = 512;
                fonte.connect(analisador);
                var dados = new Uint8Array(analisador.fftSize);
                medidor = { fonte: fonte, quadro: null };
                var passo = function () {
                    analisador.getByteTimeDomainData(dados);
                    var soma = 0;
                    for (var i = 0; i < dados.length; i++) { var x = (dados[i] - 128) / 128; soma += x * x; }
                    var n = Math.min(4, Math.round(Math.sqrt(soma / dados.length) * 40));
                    if (n !== self.nivel) self.nivel = n;
                    medidor.quadro = requestAnimationFrame(passo);
                };
                passo();
            },

            pararMedidor: function () {
                if (!medidor) return;
                cancelAnimationFrame(medidor.quadro);
                try { medidor.fonte.disconnect(); } catch (e) { /* já solto */ }
                medidor = null;
                this.nivel = 0;
            },

            /* ---------- entrar e sair ---------- */

            entrar: async function () {
                var self = this;
                this.erro = '';
                if (o.convidado && !this.nome.trim()) { this.erro = 'Escreva seu nome para entrar.'; return; }
                this.fase = 'entrando';

                var dados;
                try {
                    var r = await fetch(o.entrada, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': o.csrf },
                        body: JSON.stringify({ nome: this.nome.trim() }),
                    });
                    dados = await r.json().catch(function () { return {}; });
                    if (!r.ok) throw new Error(dados.message || 'Não consegui entrar na chamada.');
                } catch (e) {
                    this.fase = 'antes';
                    this.erro = e.message || 'Sem conexão. Tente de novo.';
                    return;
                }

                // A câmera de um celular não abre duas vezes: a prévia solta antes de a sala pegar.
                this.pararPrevia();
                chave = dados.chave;

                sala = new LK.Room({
                    adaptiveStream: true,
                    dynacast: true,
                    audioCaptureDefaults: this.microfone ? { deviceId: this.microfone } : undefined,
                });
                var redesenhar = function () { self.desenhar(); };
                sala
                    .on(LK.RoomEvent.TrackSubscribed, function (track) {
                        if (track.kind === 'audio') self.$refs.sons.appendChild(track.attach());
                        redesenhar();
                    })
                    .on(LK.RoomEvent.TrackUnsubscribed, function (track) {
                        track.detach().forEach(function (el) { el.remove(); });
                        redesenhar();
                    })
                    .on(LK.RoomEvent.ParticipantConnected, function (p) {
                        redesenhar();
                        self.chegou(p, true);
                    })
                    .on(LK.RoomEvent.ParticipantDisconnected, function (p) {
                        redesenhar();
                        self.chegou(p, false);
                    })
                    .on(LK.RoomEvent.TrackMuted, redesenhar)
                    .on(LK.RoomEvent.TrackUnmuted, redesenhar)
                    .on(LK.RoomEvent.LocalTrackPublished, redesenhar)
                    .on(LK.RoomEvent.LocalTrackUnpublished, function (pub) {
                        if (pub.source === LK.Track.Source.ScreenShare) self.tela = false;
                        redesenhar();
                    })
                    .on(LK.RoomEvent.ActiveSpeakersChanged, function () { self.marcarFalando(); })
                    .on(LK.RoomEvent.AudioPlaybackStatusChanged, function () { self.precisaSom = !sala.canPlaybackAudio; })
                    .on(LK.RoomEvent.Reconnecting, function () { self.reconectando = true; })
                    .on(LK.RoomEvent.Reconnected, function () { self.reconectando = false; })
                    .on(LK.RoomEvent.DataReceived, function (bytes, p, tipo, topico) {
                        if (topico === 'chat') self.recebeu(bytes, p);
                    })
                    .on(LK.RoomEvent.Disconnected, function (motivo) {
                        self.sinal(true);
                        self.pararSinal();
                        self.reconectando = false;
                        self.fase = 'fim';
                        self.fimMotivo = motivo === LK.DisconnectReason.ROOM_DELETED
                            ? 'A chamada foi encerrada.'
                            : (o.convidado ? 'Você saiu da chamada.' : 'Você saiu. A sala continua aberta para quem ficou.');
                        self.limpar();
                    });

                try {
                    await sala.connect(dados.url, dados.passe);
                } catch (e) {
                    sala = null;
                    this.fase = 'antes';
                    this.erro = 'Não consegui falar com o servidor da chamada. Tente de novo em instantes.';
                    this.sinal(true);
                    if (o.previa) this.ligarPrevia();
                    return;
                }

                this.fase = 'dentro';
                this.precisaSom = !sala.canPlaybackAudio;
                this.mensagens = [];
                this.sistema('Você entrou');
                this.comecarSinal();
                await this.aplicar('mic', this.mic);
                if (this.video) await this.aplicar('cam', this.cam);
                this.desenhar();

                if (o.acessarAoEntrar) this.acessar(o.acessarAoEntrar);
            },

            sair: function () {
                if (sala) sala.disconnect();
            },

            /** Encerrar para todos (só quem atende): pede confirmação; o formulário fecha a sala no servidor. */
            encerrar: function (form) {
                if (!this.confirmandoFim) { this.confirmandoFim = true; return; }
                this.sinal(true);
                this.pararSinal();
                if (sala) { sala.removeAllListeners(); sala.disconnect(); }
                form.submit();
            },

            entrarDeNovo: function () {
                this.fase = 'antes';
                if (o.previa) this.ligarPrevia();
                if (!o.convidado) this.entrar();
            },

            /* ---------- presença ---------- */

            comecarSinal: function () {
                var self = this;
                this.pararSinal();
                sinalTimer = setInterval(function () { self.sinal(false); }, SINAL_A_CADA);
            },

            pararSinal: function () {
                if (sinalTimer) { clearInterval(sinalTimer); sinalTimer = null; }
            },

            /** "Continuo aqui" ou "saí". Saindo da página, vai por beacon, que sobrevive ao fechar. */
            sinal: function (saindo, beacon) {
                var self = this;
                if (!chave || !o.presenca) return;
                var c = chave;
                if (saindo) chave = null;

                if (beacon && navigator.sendBeacon) {
                    var f = new FormData();
                    f.append('_token', o.csrf);
                    f.append('chave', c);
                    f.append('saindo', '1');
                    navigator.sendBeacon(o.presenca, f);
                    return;
                }

                fetch(o.presenca, {
                    method: 'POST',
                    keepalive: true,
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': o.csrf },
                    body: JSON.stringify({ chave: c, saindo: !!saindo }),
                }).then(function (r) { return r.ok ? r.json() : null; }).then(function (d) {
                    if (d && 'recado' in d) self.recado = d.recado || '';
                }).catch(function () { /* o próximo sinal tenta de novo */ });
            },

            /* ---------- dentro ---------- */

            aplicar: async function (qual, ligar) {
                if (!sala) return;
                try {
                    if (qual === 'mic') await sala.localParticipant.setMicrophoneEnabled(ligar);
                    if (qual === 'cam') await sala.localParticipant.setCameraEnabled(ligar);
                    if (qual === 'tela') await sala.localParticipant.setScreenShareEnabled(ligar, { audio: false });
                    this[qual] = ligar;
                } catch (e) {
                    this[qual] = false;
                    // Cancelar a escolha da tela não é erro de ninguém.
                    if (qual !== 'tela') {
                        this.aviso = qual === 'mic'
                            ? 'O navegador não liberou o microfone. Libere no cadeado ao lado do endereço.'
                            : 'O navegador não liberou a câmera. Libere no cadeado ao lado do endereço.';
                    }
                }
                this.desenhar();
            },

            alternar: function (qual) {
                if (this.fase !== 'dentro') {
                    this[qual] = !this[qual];
                    if (o.previa) {
                        if (!this[qual]) this.pararPrevia(qual === 'mic' ? 'audio' : 'video');
                        else this.ligarPrevia();
                    }
                    return;
                }
                this.aplicar(qual, !this[qual]);
            },

            ouvir: function () {
                var self = this;
                this.somPronto();
                if (sala) sala.startAudio().then(function () { self.precisaSom = false; });
            },

            /** Alguém entrou ou saiu: aviso, linha no chat e, ao entrar, um toque. */
            chegou: function (p, entrou) {
                var nome = primeiroNome(p.name || p.identity);
                this.avisar(nome + (entrou ? ' entrou' : ' saiu'));
                this.sistema(nome + (entrou ? ' entrou' : ' saiu'));
                if (entrou) this.bip([660, 880]);
            },

            avisar: function (texto) {
                var self = this;
                var id = ++seq;
                this.avisos.push({ id: id, texto: texto });
                setTimeout(function () { self.avisos = self.avisos.filter(function (a) { return a.id !== id; }); }, 4000);
            },

            /* ---------- chat ---------- */

            enviar: async function () {
                var texto = this.texto.trim().slice(0, LIMITE_DA_MENSAGEM);
                if (!texto || !sala) return;
                try {
                    await sala.localParticipant.publishData(new TextEncoder().encode(JSON.stringify({ texto: texto })), { reliable: true, topic: 'chat' });
                    this.mensagens.push({ id: ++seq, eu: true, de: 'Você', texto: texto, hora: hora() });
                    this.texto = '';
                    this.rolarChat();
                } catch (e) {
                    this.aviso = 'Não consegui mandar a mensagem. Tente de novo.';
                }
            },

            recebeu: function (bytes, p) {
                var texto;
                try { texto = String(JSON.parse(new TextDecoder().decode(bytes)).texto || '').slice(0, LIMITE_DA_MENSAGEM); } catch (e) { return; }
                if (!texto) return;
                this.mensagens.push({ id: ++seq, eu: false, de: primeiroNome(p ? (p.name || p.identity) : '?'), texto: texto, hora: hora() });
                if (this.aba !== 'chat' || document.visibilityState !== 'visible') {
                    this.naoLidas++;
                    this.bip([880]);
                }
                this.rolarChat();
            },

            sistema: function (texto) {
                this.mensagens.push({ id: ++seq, sistema: true, texto: texto + ' · ' + hora() });
                this.rolarChat();
            },

            rolarChat: function () {
                var self = this;
                this.$nextTick(function () { var c = self.$refs.chat; if (c) c.scrollTop = c.scrollHeight; });
            },

            /* ---------- convite e acesso remoto ---------- */

            copiar: function (texto, el) {
                navigator.clipboard.writeText(texto).then(function () {
                    var antes = el.textContent;
                    el.textContent = 'Copiado';
                    setTimeout(function () { el.textContent = antes; }, 2000);
                });
            },

            convidarPeloSuporte: async function (url) {
                this.msgConvite = 'Enviando…';
                try {
                    var r = await fetch(url, { method: 'POST', headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': o.csrf } });
                    var d = await r.json().catch(function () { return {}; });
                    this.msgConvite = d.message || (r.ok ? 'Convite enviado.' : 'Não consegui enviar. Tente de novo.');
                } catch (e) {
                    this.msgConvite = 'Sem conexão. Tente de novo.';
                }
            },

            acessar: async function (url) {
                this.aviso = '';
                try {
                    var r = await fetch(url, { method: 'POST', headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': o.csrf } });
                    var d = await r.json();
                    if (!r.ok) throw new Error(d.message || '');
                    this.acessoAberto = d.encerrar;
                    this.aviso = d.mensagem;
                    // Abrir o rustdesk:// não troca a página: a chamada segue.
                    window.location.href = d.url;
                } catch (e) {
                    this.aviso = 'Não consegui registrar o acesso remoto. Tente de novo.';
                }
            },

            encerrarAcesso: async function () {
                if (!this.acessoAberto) return;
                try {
                    await fetch(this.acessoAberto, { method: 'POST', headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': o.csrf } });
                    this.acessoAberto = null;
                    this.aviso = 'Acesso remoto encerrado.';
                } catch (e) {
                    this.aviso = 'Não consegui encerrar o acesso. Tente de novo.';
                }
            },

            /* ---------- som ---------- */

            audio: function () {
                if (!ctx) {
                    var C = window.AudioContext || window.webkitAudioContext;
                    if (!C) return null;
                    ctx = new C();
                }
                return ctx;
            },

            somPronto: function () {
                var c = this.audio();
                if (c && c.state === 'suspended') c.resume();
            },

            /** Um toque curto, feito na hora (sem arquivo de som). */
            bip: function (notas) {
                var c = this.audio();
                if (!c || c.state !== 'running') return;
                notas.forEach(function (f, i) {
                    var osc = c.createOscillator();
                    var g = c.createGain();
                    var t = c.currentTime + i * 0.13;
                    osc.frequency.value = f;
                    g.gain.setValueAtTime(0.0001, t);
                    g.gain.exponentialRampToValueAtTime(0.08, t + 0.02);
                    g.gain.exponentialRampToValueAtTime(0.0001, t + 0.12);
                    osc.connect(g).connect(c.destination);
                    osc.start(t);
                    osc.stop(t + 0.13);
                });
            },

            /* ---------- desenho ---------- */

            limpar: function () {
                if (this.$refs.palco) this.$refs.palco.replaceChildren();
                if (this.$refs.miniaturas) this.$refs.miniaturas.replaceChildren();
                if (this.$refs.sons) this.$refs.sons.replaceChildren();
                this.pessoas = [];
                this.equipeDentro = null;
            },

            quadro: function (p, pub, jeito) {
                var caixa = document.createElement('div');
                caixa.className = 'alfaroom-quadro' + (jeito === 'grande' ? ' alfaroom-quadro-grande' : jeito === 'grade' ? ' alfaroom-quadro-grade' : '');
                caixa.dataset.id = p.identity;
                if (p.isSpeaking) caixa.classList.add('alfaroom-falando');
                var eu = p === sala.localParticipant;
                var nome = eu ? 'Você' : (p.name || p.identity);
                var ehTela = pub && pub.source === LK.Track.Source.ScreenShare;

                if (pub && pub.track && !pub.isMuted) {
                    var video = document.createElement('video');
                    video.autoplay = true;
                    video.playsInline = true;
                    video.muted = true;
                    if (ehTela) video.className = 'alfaroom-tela';
                    pub.track.attach(video);
                    caixa.appendChild(video);
                } else {
                    var ini = document.createElement('div');
                    ini.className = 'alfaroom-iniciais';
                    ini.textContent = iniciais(eu ? (this.nome || 'Você') : nome);
                    caixa.appendChild(ini);
                }

                var rotulo = document.createElement('span');
                rotulo.className = 'alfaroom-rotulo';
                rotulo.textContent = ehTela ? (eu ? 'Sua tela' : 'Tela de ' + primeiroNome(nome)) : nome;
                caixa.appendChild(rotulo);

                if (!ehTela && !p.isMicrophoneEnabled) {
                    var mudo = document.createElement('span');
                    mudo.className = 'alfaroom-mudo';
                    mudo.title = 'Microfone fechado';
                    mudo.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><rect x="9" y="3" width="6" height="11" rx="3"></rect><path d="M5 11a7 7 0 0 0 14 0M3 3l18 18"></path></svg>';
                    caixa.appendChild(mudo);
                }

                return caixa;
            },

            desenhar: function () {
                if (!sala || !this.$refs.palco) return;
                var Fonte = LK.Track.Source;
                var local = sala.localParticipant;
                var remotos = Array.from(sala.remoteParticipants.values());
                var todos = [local].concat(remotos);
                var self = this;

                // Solta os vídeos de antes: cada redesenho liga de novo.
                todos.forEach(function (p) {
                    p.videoTrackPublications.forEach(function (pub) {
                        if (pub.track) pub.track.detach().forEach(function (el) { if (el.tagName === 'VIDEO') el.remove(); });
                    });
                });

                var tela = null;
                todos.some(function (p) {
                    var pub = p.getTrackPublication(Fonte.ScreenShare);
                    if (pub && pub.track) { tela = { p: p, pub: pub }; return true; }
                    return false;
                });

                var palco = [];
                var mini = [];

                if (!tela && o.arranjo === 'grade') {
                    // Reunião e áudio: todos do mesmo tamanho.
                    var grade = document.createElement('div');
                    grade.className = 'alfaroom-grade';
                    grade.style.gridTemplateColumns = 'repeat(' + Math.ceil(Math.sqrt(todos.length)) + ', minmax(0, 1fr))';
                    todos.forEach(function (p) { grade.appendChild(self.quadro(p, p.getTrackPublication(Fonte.Camera), 'grade')); });
                    palco.push(grade);
                } else {
                    // No palco: a tela compartilhada, se houver; senão, quem importa para quem olha —
                    // o cliente quer ver quem atende; quem atende, o cliente.
                    var alvo = remotos.filter(function (p) { return ehConvidado(p) !== !!o.convidado; })[0] || remotos[0] || local;
                    var destaque = tela || { p: alvo, pub: alvo.getTrackPublication(Fonte.Camera) };
                    palco.push(this.quadro(destaque.p, destaque.pub, 'grande'));
                    todos.forEach(function (p) {
                        if (!tela && p === destaque.p) return;
                        mini.push(self.quadro(p, p.getTrackPublication(Fonte.Camera), 'mini'));
                    });
                }

                this.$refs.palco.replaceChildren.apply(this.$refs.palco, palco);
                this.$refs.miniaturas.replaceChildren.apply(this.$refs.miniaturas, mini);
                this.atualizarPessoas();
            },

            /** Só troca o destaque de quem fala, sem refazer os vídeos. */
            marcarFalando: function () {
                if (!sala) return;
                var falando = {};
                sala.activeSpeakers.forEach(function (p) { falando[p.identity] = true; });
                [this.$refs.palco, this.$refs.miniaturas].forEach(function (raiz) {
                    if (!raiz) return;
                    raiz.querySelectorAll('[data-id]').forEach(function (el) {
                        el.classList.toggle('alfaroom-falando', !!falando[el.dataset.id]);
                    });
                });
                this.atualizarPessoas();
            },

            atualizarPessoas: function () {
                if (!sala) return;
                var self = this;
                var local = sala.localParticipant;
                var todos = [local].concat(Array.from(sala.remoteParticipants.values()));
                this.pessoas = todos.map(function (p) {
                    var eu = p === local;
                    return {
                        id: p.identity,
                        // O nome de quem está nesta tela: o do Matriz, ou o que o cliente digitou.
                        nome: eu ? (self.nome.trim() || 'Você') + ' (você)' : (p.name || p.identity),
                        convidado: eu ? !!o.convidado : ehConvidado(p),
                        falando: p.isSpeaking,
                        mudo: !p.isMicrophoneEnabled,
                    };
                });
                this.equipeDentro = todos.some(function (p) { return p !== local && !ehConvidado(p); }) || !o.convidado;
            },
        };
    }

    document.addEventListener('alpine:init', function () {
        window.Alpine.data('salaRoom', salaRoom);
    });
})();
