// Excerpt from public/assets/js/remoto.js (LabInstaller admin panel).
// Remote terminal to a lab PC, inside the panel, through the MeshCentral relay + xterm.js.
// Helpers such as post(), esc(), ok(), aviso(), abrir() and CreateAgentRedirect() live elsewhere in the panel.


/* ── Terminal do posto (linha de comandos / PowerShell), pelo MeshCentral ────────
   Como o ecra remoto: o servidor cria uma partilha SO de terminal (devicesharing
   --type terminal) e devolve o cookie; o browser liga-se ao retransmissor do
   MeshCentral e desenha o terminal com o xterm.js (copiado do MeshCentral, ver
   assets/mesh/LEIA-ME.txt; carregado so na primeira vez que se abre um terminal).
   Shells (protocolo do MeshCentral): 6 PowerShell e 1 cmd como administrador (SYSTEM);
   9 PowerShell e 8 cmd na sessao do utilizador que esta no posto.
   Ao fechar a janela a partilha e apagada (como no ecra remoto). */
let trmPartilha = null;   // id da partilha aberta
let trmDados = null;      // resposta de /api/remoto/acesso (cookie, retransmissor)
let trmLigacao = null;    // CreateAgentRedirect do MeshCentral
let trmXterm = null, trmFit = null, trmResize = null, trmPc = null;
const TRM_SHELLS = { 6: 'PowerShell (administrador)', 1: 'Linha de comandos (administrador)', 9: 'PowerShell do utilizador com sessão', 8: 'Linha de comandos do utilizador com sessão' };

function carregarXterm() {
    if (window.Terminal && window.FitAddon) return Promise.resolve();
    if (!document.getElementById('cssXterm')) {
        const l = document.createElement('link');
        l.id = 'cssXterm'; l.rel = 'stylesheet'; l.href = 'assets/mesh/xterm.css';
        document.head.appendChild(l);
    }
    const script = src => new Promise((ok_, falha) => {
        const s = document.createElement('script');
        s.src = src; s.onload = ok_; s.onerror = () => falha(new Error('Não foi possível carregar ' + src));
        document.head.appendChild(s);
    });
    return script('assets/mesh/xterm-min.js').then(() => script('assets/mesh/xterm-addon-fit-min.js'));
}

async function abrirTerminal(pcId, forcar) {
    const pc = pcPorId(pcId) || {};
    trmPc = { id: Number(pcId), nome: pc.nome || '' };
    document.getElementById('trmTitulo').textContent = 'Terminal · ' + (trmPc.nome || 'posto');
    document.getElementById('trmInfo').textContent = '';
    const corpo = document.getElementById('trmCorpo');
    corpo.innerHTML = '<div class="desktop-msg">A preparar a ligação ao posto&hellip;</div>';
    abrir('mdTerminal');
    try {
        await carregarXterm();
        const d = await post('/api/remoto/acesso', { pc: pcId, forcar: !!forcar, tipo: 'terminal' });
        if (!document.getElementById('mdTerminal').classList.contains('open')) {
            post('/api/remoto/terminar', { partilha: d.partilha }).catch(() => {});
            return;
        }
        trmPartilha = d.partilha; trmDados = d;
        document.getElementById('trmInfo').textContent = 'grupo ' + d.grupo + ' · termina ao fechar (máx. ' + d.minutos + ' min)';
        ligarTerminal();
    } catch (e) {
        if (e.status === 409 && e.dados && e.dados.desligado) {
            corpo.innerHTML = `<div class="desktop-msg"><div>
                <div style="font-size:15px;margin-bottom:6px">&#9888;&#65039; ${esc(e.message)}</div>
                <div style="opacity:.8;margin-bottom:18px">Se o posto j&aacute; estiver ligado (o estado pode estar atrasado alguns segundos),
                    podes abrir na mesma. Se estiver mesmo desligado, liga-o primeiro.</div>
                <div class="btn-row" style="justify-content:center">
                    <button onclick="abrirTerminal(${Number(pcId)}, true)">Abrir na mesma</button>
                    <button class="btn-secondary" onclick="fecharTerminal(); ligarPcs([${Number(pcId)}], '${escJs(trmPc.nome)}')">&#9889; Ligar o posto</button>
                    <button class="btn-ghost" style="color:#cbd5e1" onclick="fecharTerminal()">Cancelar</button>
                </div></div></div>`;
            return;
        }
        corpo.innerHTML = `<div class="desktop-msg">&#9888;&#65039; ${esc(e.message)}</div>`;
    }
}

function ligarTerminal() {
    pararTerminal();
    const d = trmDados;
    if (!d) return;
    const shell = Number(document.getElementById('trmShell').value) || 6;
    const corpo = document.getElementById('trmCorpo');
    corpo.innerHTML = '<div class="trm-area" id="trmArea"></div><div class="desktop-msg" id="trmEstado">A ligar ao posto&hellip;</div>';

    trmXterm = new Terminal({ cursorBlink: true, fontSize: 14, scrollback: 5000,
                              fontFamily: 'Cascadia Mono, Consolas, "Courier New", monospace',
                              theme: { background: '#0c0c0c' } });
    trmFit = new FitAddon.FitAddon();
    trmXterm.loadAddon(trmFit);
    trmXterm.open(document.getElementById('trmArea'));
    try { trmFit.fit(); } catch (_) {}
    // Ctrl+C com texto selecionado copia (sem selecao vai para o posto e interrompe, como num terminal)
    trmXterm.attachCustomKeyEventHandler(ev => {
        if (ev.type === 'keydown' && (ev.ctrlKey || ev.metaKey) && !ev.altKey && ev.key.toLowerCase() === 'c' && trmXterm.hasSelection()) {
            copiarTerminal(); return false;
        }
        return true;
    });
    trmXterm.onData(t => { if (trmLigacao) trmLigacao.sendText(t); });
    trmXterm.onResize(() => {
        clearTimeout(trmResize);
        trmResize = setTimeout(() => {
            if (trmLigacao && trmLigacao.sendCtrlMsg) {
                trmLigacao.sendCtrlMsg(JSON.stringify({ ctrlChannel: '102938', type: 'termsize', cols: trmXterm.cols, rows: trmXterm.rows }));
            }
        }, 200);
    });

    const tunel = {
        protocol: shell,
        xxStateChange: () => {},
        ProcessBinaryData: data => { if (trmXterm) trmXterm.write(typeof data === 'string' ? data : new Uint8Array(data)); },
        ProcessData: data => { if (trmXterm) trmXterm.write(data); },
    };
    trmLigacao = CreateAgentRedirect(null, tunel, null, d.authCookie, null, '/');
    trmLigacao.relayBase = d.relay;
    trmLigacao.attemptWebRTC = false;
    trmLigacao.options = { cols: trmXterm.cols, rows: trmXterm.rows };
    trmLigacao.onStateChanged = (_, estado) => {
        const m = document.getElementById('trmEstado');
        if (!m) return;
        if (estado === 3) { m.style.display = 'none'; trmXterm.focus(); }
        else if (estado === 0) {
            m.style.display = '';
            m.innerHTML = `<div><div style="margin-bottom:14px">Liga&ccedil;&atilde;o terminada.</div>
                <button class="btn-small" onclick="ligarTerminal()">&#8635; Ligar de novo</button></div>`;
        }
    };
    trmLigacao.onConsoleMessageChange = () => {
        const m = document.getElementById('trmEstado');
        if (m && trmLigacao && trmLigacao.consoleMessage) { m.style.display = ''; m.textContent = trmLigacao.consoleMessage; }
    };
    trmLigacao.Start(null);
}

function pararTerminal() {
    if (trmLigacao) { try { trmLigacao.Stop(); } catch (_) {} trmLigacao = null; }
    if (trmXterm) { try { trmXterm.dispose(); } catch (_) {} trmXterm = null; trmFit = null; }
}

function fecharTerminal() {
    pararTerminal();
    document.getElementById('trmCorpo').innerHTML = '';
    document.getElementById('mdTerminal').classList.remove('open');
    if (document.fullscreenElement) document.exitFullscreen().catch(() => {});
    trmDados = null;
    if (trmPartilha) {
        const id = trmPartilha;
        trmPartilha = null;
        post('/api/remoto/terminar', { partilha: id }).catch(() => {});
    }
}

/** Copia o texto selecionado no terminal para a area de transferencia deste PC. */
function copiarTerminal() {
    if (!trmXterm) return;
    const t = trmXterm.getSelection();
    if (!t) { aviso('Seleciona primeiro o texto no terminal (arrasta com o rato).'); return; }
    const feito = () => ok('Copiado: ' + t.length + ' caracteres');
    if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(t).then(feito, () => copiarAntigo(t) && feito()); }
    else if (copiarAntigo(t)) feito();
    trmXterm.focus();
}
function copiarAntigo(t) {
    const ta = document.createElement('textarea');
    ta.value = t; ta.style.position = 'fixed'; ta.style.opacity = '0';
    document.body.appendChild(ta); ta.select();
    let r = false;
    try { r = document.execCommand('copy'); } catch (_) {}
    ta.remove();
    return r;
}

function ecraInteiroTerminal() {
    const c = document.getElementById('trmCorpo').parentElement;
    if (c.requestFullscreen) c.requestFullscreen().then(() => { if (trmXterm) trmXterm.focus(); }).catch(() => {});
}

// O terminal acompanha o tamanho da janela
window.addEventListener('resize', () => { if (trmFit) { try { trmFit.fit(); } catch (_) {} } });
document.addEventListener('fullscreenchange', () => setTimeout(() => { if (trmFit) { try { trmFit.fit(); } catch (_) {} } }, 100));

// Fechar o separador com o terminal aberto: apaga a partilha na mesma
window.addEventListener('pagehide', () => {
    if (!trmPartilha) return;
    try {
        fetch(scriptName + '/api/remoto/terminar', {
            method: 'POST', keepalive: true,
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
            body: JSON.stringify({ partilha: trmPartilha })
        });
    } catch (_) {}
});
