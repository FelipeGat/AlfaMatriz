/*
 * AlfaRoom, a chamada no navegador (10/12/2026). A mesma para quem atende e
 * para o cliente: entra com o passe que o Matriz dá, mostra quem está na sala
 * e liga e desliga microfone, câmera e tela.
 *
 * Arquivo estático, e não do Vite, de propósito: carrega só nas duas páginas
 * de chamada, junto com o livekit-client (public/js/livekit-client-*.umd.js,
 * conferido contra o pacote do npm), sem pesar no resto do sistema.
 *
 * O palco é montado à mão (e não pelo Alpine) porque o vídeo é um elemento
 * vivo que o LiveKit liga e desliga: refazer o HTML a cada mudança cortaria a
 * imagem. O Alpine cuida só dos botões, da fase e da lista de pessoas.
 */
(function () {
    'use strict';

    function iniciais(nome) {
        // Só palavras que começam com letra: "Maria (teste)" vira "M", e não "M(".
        var palavras = (nome || '').trim().split(/\s+/).filter(function (p) { return /^\p{L}/u.test(p); });
        return (palavras.slice(0, 2).map(function (p) { return p[0]; }).join('') || '?').toUpperCase();
    }

    function ehConvidado(p) {
        try { return !!JSON.parse(p.metadata || '{}').convidado; } catch (e) { return false; }
    }

    function chamadaAlfaRoom(o) {
        var LK = window.LivekitClient;
        var sala = null;

        return {
            fase: 'antes', // antes | entrando | dentro | fim
            erro: '',
            aviso: '',
            nome: o.nome || '',
            mic: true,
            cam: !!o.camera,
            tela: false,
            podeTela: !!(navigator.mediaDevices && navigator.mediaDevices.getDisplayMedia),
            precisaSom: false,
            pessoas: [],
            fimMotivo: '',
            acessoAberto: null,

            init: function () {
                var self = this;
                window.addEventListener('pagehide', function () { if (sala) sala.disconnect(); });
                if (!LK) { this.erro = 'Não consegui carregar a chamada. Recarregue a página.'; }
                if (!window.isSecureContext) { this.erro = 'A chamada só funciona em endereço seguro (https).'; }
                // Para o botão "Acessar" do lado: ele lembra o acesso aberto.
                this.$watch('fase', function (f) { if (f === 'fim' && self.acessoAberto) self.aviso = 'O acesso remoto continua aberto: encerre na tela de Acesso remoto.'; });
            },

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

                sala = new LK.Room({ adaptiveStream: true, dynacast: true });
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
                    .on(LK.RoomEvent.ParticipantConnected, redesenhar)
                    .on(LK.RoomEvent.ParticipantDisconnected, redesenhar)
                    .on(LK.RoomEvent.TrackMuted, redesenhar)
                    .on(LK.RoomEvent.TrackUnmuted, redesenhar)
                    .on(LK.RoomEvent.LocalTrackPublished, redesenhar)
                    .on(LK.RoomEvent.LocalTrackUnpublished, function (pub) {
                        if (pub.source === LK.Track.Source.ScreenShare) self.tela = false;
                        redesenhar();
                    })
                    .on(LK.RoomEvent.AudioPlaybackStatusChanged, function () { self.precisaSom = !sala.canPlaybackAudio; })
                    .on(LK.RoomEvent.Disconnected, function (motivo) {
                        self.fase = 'fim';
                        self.fimMotivo = motivo === LK.DisconnectReason.ROOM_DELETED ? 'A chamada foi encerrada.' : 'Você saiu da chamada.';
                        self.limpar();
                    });

                try {
                    await sala.connect(dados.url, dados.passe);
                } catch (e) {
                    sala = null;
                    this.fase = 'antes';
                    this.erro = 'Não consegui falar com o servidor da chamada. Tente de novo em instantes.';
                    return;
                }

                this.fase = 'dentro';
                this.precisaSom = !sala.canPlaybackAudio;
                await this.aplicar('mic', this.mic);
                await this.aplicar('cam', this.cam);
                this.desenhar();

                if (o.acessarAoEntrar) this.acessar(o.acessarAoEntrar);
            },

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
                if (this.fase !== 'dentro') { this[qual] = !this[qual]; return; }
                this.aplicar(qual, !this[qual]);
            },

            ouvir: function () {
                var self = this;
                if (sala) sala.startAudio().then(function () { self.precisaSom = false; });
            },

            sair: function () {
                if (sala) sala.disconnect();
            },

            /** Encerrar (só quem atende): sai antes, e o formulário fecha a sala para todos. */
            encerrar: function (form) {
                if (sala) { sala.removeAllListeners(); sala.disconnect(); }
                form.submit();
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

            limpar: function () {
                if (this.$refs.palco) this.$refs.palco.replaceChildren();
                if (this.$refs.miniaturas) this.$refs.miniaturas.replaceChildren();
                if (this.$refs.sons) this.$refs.sons.replaceChildren();
                this.pessoas = [];
            },

            quadro: function (p, pub, grande) {
                var caixa = document.createElement('div');
                caixa.className = grande ? 'alfaroom-quadro alfaroom-quadro-grande' : 'alfaroom-quadro';
                var eu = p === sala.localParticipant;
                var nome = eu ? 'Você' : (p.name || p.identity);

                if (pub && pub.track && !pub.isMuted) {
                    var video = document.createElement('video');
                    video.autoplay = true;
                    video.playsInline = true;
                    video.muted = true;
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
                var ehTela = pub && pub.source === LK.Track.Source.ScreenShare;
                rotulo.textContent = ehTela ? (eu ? 'Sua tela' : 'Tela de ' + nome) : nome;
                caixa.appendChild(rotulo);

                return caixa;
            },

            desenhar: function () {
                if (!sala || !this.$refs.palco) return;
                var Fonte = LK.Track.Source;
                var local = sala.localParticipant;
                var remotos = Array.from(sala.remoteParticipants.values());
                var todos = [local].concat(remotos);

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

                // No palco: a tela compartilhada, se houver; senão, a primeira pessoa
                // de fora (quem atende quer ver o cliente, e o cliente quer ver quem atende).
                var destaque = tela || { p: remotos[0] || local, pub: (remotos[0] || local).getTrackPublication(Fonte.Camera) };
                var palco = [this.quadro(destaque.p, destaque.pub, true)];
                var mini = [];
                var self = this;
                todos.forEach(function (p) {
                    if (!tela && p === destaque.p) return;
                    mini.push(self.quadro(p, p.getTrackPublication(Fonte.Camera), false));
                });

                this.$refs.palco.replaceChildren.apply(this.$refs.palco, palco);
                this.$refs.miniaturas.replaceChildren.apply(this.$refs.miniaturas, mini);

                this.pessoas = todos.map(function (p) {
                    // O nome de quem está nesta tela: o do Matriz, ou o que o cliente digitou.
                    return { id: p.identity, nome: p === local ? (self.nome.trim() || 'Você') + ' (você)' : (p.name || p.identity), convidado: ehConvidado(p) };
                });
            },
        };
    }

    document.addEventListener('alpine:init', function () {
        window.Alpine.data('chamadaAlfaRoom', chamadaAlfaRoom);
    });
})();
