/* IDD Recon — JS */
(function () {
    'use strict';
    const csrf = document.querySelector('meta[name=csrf]')?.content || '';

    function esc(s) {
        return String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    }

    async function api(action, params = {}, method = 'GET') {
        let url = 'api.php?a=' + encodeURIComponent(action);
        const opt = { method, headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json', 'X-CSRF': csrf } };
        if (method === 'GET') {
            for (const [k, v] of Object.entries(params)) url += '&' + encodeURIComponent(k) + '=' + encodeURIComponent(v);
        } else {
            const fd = new FormData();
            fd.append('csrf', csrf);
            for (const [k, v] of Object.entries(params)) fd.append(k, v);
            opt.body = fd;
        }
        const r = await fetch(url, opt);
        const j = await r.json().catch(() => ({ error: 'Resposta inválida' }));
        if (!r.ok) throw new Error(j.error || ('HTTP ' + r.status));
        return j;
    }
    window.IDD = { api, esc };

    /* confirmações */
    document.addEventListener('submit', e => {
        const msg = e.target.getAttribute('data-confirm');
        if (msg && !confirm(msg)) e.preventDefault();
    });
    document.addEventListener('click', e => {
        const a = e.target.closest('[data-confirm]');
        if (a && a.tagName === 'A' && !confirm(a.getAttribute('data-confirm'))) e.preventDefault();
    });

    /* ---------------------------------------------------- nova pesquisa */
    const sform = document.getElementById('scanform');
    if (sform) {
        const out = document.getElementById('sitecount');
        let t = null;
        const update = () => {
            clearTimeout(t);
            t = setTimeout(async () => {
                const fd = new FormData(sform);
                const p = { profile: fd.get('profile') || 'quick', nsfw: fd.get('nsfw') ? 1 : 0, strict: fd.get('strict') ? 1 : 0, tags: fd.getAll('tags[]').join(',') };
                try {
                    const j = await api('count_sites', p);
                    if (out) out.textContent = j.count.toLocaleString('pt-PT') + ' sites';
                } catch (err) { /* ignora */ }
            }, 200);
        };
        sform.addEventListener('change', update);
        update();
        const q = document.getElementById('q');
        const mode = document.getElementById('qmode');
        const isEmail = v => /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(v.trim());
        const sync = () => {
            const em = isEmail(q.value);
            mode.textContent = em ? 'Email' : 'Username';
            document.querySelectorAll('.user-only').forEach(el => el.style.display = em ? 'none' : '');
            document.querySelectorAll('.email-only').forEach(el => el.style.display = em ? '' : 'none');
        };
        q?.addEventListener('input', sync);
        sync();
    }

    /* ------------------------------------------------ página de pesquisa */
    const sv = document.getElementById('scanview');
    if (sv) {
        const scanId = sv.dataset.id;
        const state = { last: 0, items: { found: [], uncertain: [], error: [], not_found: [], invalid: [] }, tab: 'found', filter: '' };
        const bar = document.getElementById('pbar');
        const plabel = document.getElementById('plabel');
        const pstatus = document.getElementById('pstatus');
        const list = document.getElementById('rlist');
        const fin = document.getElementById('rfilter');
        const cancelBtn = document.getElementById('cancelbtn');

        const render = () => {
            const items = state.items[state.tab] || [];
            const f = state.filter.toLowerCase();
            const shown = f ? items.filter(r => (r.name + ' ' + r.host + ' ' + (r.tags || []).join(' ')).toLowerCase().includes(f)) : items;
            if (!shown.length) { list.innerHTML = '<div class="empty">Sem resultados nesta categoria.</div>'; return; }
            const rel = r => r.health === 'ok' ? '<span class="rel rel-ok-t" title="Regra validada no último autoteste">✔ validado</span>'
                : (r.health === 'fail' ? '<span class="rel rel-fail-t" title="A regra deste site falhou no último autoteste — confirmar manualmente">⚠ confirmar</span>'
                : (r.health === 'unconfirmed' ? '<span class="rel" title="O módulo não dá falsos positivos, mas nunca confirmou uma conta de teste">· sem confirmação</span>' : '<span class="rel" title="Ainda não testado">· por testar</span>'));
            list.innerHTML = '<div class="cards">' + shown.slice(0, 3000).map(r => `
                <div class="rcard rel-${esc(r.health)}">
                    <div class="top"><span class="name" title="${esc(r.name)}">${esc(r.name)}</span>${r.status === 'found' ? rel(r) : '<span class="badge b-' + esc(r.status) + '">' + esc(r.label) + '</span>'}</div>
                    ${r.url ? (/^https?:\/\//i.test(r.url) ? `<a class="url" href="${esc(r.url)}" target="_blank" rel="noopener noreferrer" title="${esc(r.url)}">${esc(r.url)}</a>` : `<span class="url">${esc(r.url)}</span>`) : ''}
                    <div class="meta">${(r.tags || []).slice(0, 4).map(t => '<span class="tag">' + esc(t) + '</span>').join('')}
                        ${r.http_code ? '<span>HTTP ' + esc(r.http_code) + '</span>' : ''}${r.ms ? '<span>' + esc(r.ms) + ' ms</span>' : ''}
                        ${r.detail ? '<span>' + esc(r.detail) + '</span>' : ''}
                        ${sv.dataset.admin === '1' ? (r.site_id ? '<a href="site.php?id=' + esc(r.site_id) + '">regra</a>' : '<a href="email.php#m-' + esc(r.module) + '">módulo</a>') : ''}</div>
                    ${r.extra && Object.keys(r.extra).length ? '<dl class="extra">' + Object.entries(r.extra).map(([k, v]) => '<dt>' + esc(k) + '</dt><dd>' + esc(typeof v === 'object' ? JSON.stringify(v) : v) + '</dd>').join('') + '</dl>' : ''}
                </div>`).join('') + '</div>' + (shown.length > 3000 ? '<div class="empty">A mostrar 3000 de ' + shown.length + '. Use o filtro ou exporte.</div>' : '');
        };
        const counts = () => {
            for (const k of Object.keys(state.items)) {
                const el = document.querySelector('.tabs [data-tab=' + k + '] .n');
                if (el) el.textContent = state.items[k].length;
            }
        };
        document.querySelectorAll('.tabs button').forEach(b => b.addEventListener('click', () => {
            document.querySelectorAll('.tabs button').forEach(x => x.classList.remove('on'));
            b.classList.add('on');
            state.tab = b.dataset.tab;
            render();
        }));
        fin?.addEventListener('input', () => { state.filter = fin.value; render(); });
        cancelBtn?.addEventListener('click', async () => {
            if (!confirm('Cancelar esta pesquisa?')) return;
            try { await api('scan_cancel', { id: scanId }, 'POST'); } catch (e) { alert(e.message); }
        });

        const poll = async () => {
            let j;
            try { j = await api('scan_poll', { id: scanId, since: state.last }); }
            catch (e) { pstatus.textContent = e.message; setTimeout(poll, 3000); return; }
            for (const r of j.results) {
                (state.items[r.status] ||= []).push(r);
                state.last = Math.max(state.last, r.id);
            }
            state.items.found.sort((a, b) => (a.rank || 1e9) - (b.rank || 1e9));
            const s = j.scan;
            const pct = s.total ? Math.min(100, Math.round(s.done_count * 100 / s.total)) : (s.status === 'done' ? 100 : 0);
            bar.style.width = pct + '%';
            plabel.textContent = s.done_count.toLocaleString('pt-PT') + ' / ' + s.total.toLocaleString('pt-PT') + ' (' + pct + '%)';
            pstatus.innerHTML = '<span class="badge b-' + esc(s.status) + '">' + esc(s.status_label) + '</span>' + (s.error ? ' ' + esc(s.error) : '');
            document.getElementById('foundcount').textContent = s.found_count;
            counts();
            if (j.results.length) state.dirty = true;
            if (!j.more && (state.dirty || state.first !== true)) { render(); state.first = true; state.dirty = false; }
            const live = s.status === 'queued' || s.status === 'running';
            if (cancelBtn) cancelBtn.style.display = live ? '' : 'none';
            if (j.more) setTimeout(poll, 50);
            else if (live) setTimeout(poll, j.results.length >= 500 ? 300 : 1200);
            else document.querySelectorAll('.when-done').forEach(el => el.style.display = '');
        };
        poll();
    }

    /* ------------------------------------------------- trabalhos (auto) */
    const jobsAuto = document.querySelector('[data-autorefresh]');
    if (jobsAuto) setTimeout(() => location.reload(), parseInt(jobsAuto.dataset.autorefresh, 10) * 1000);

    /* ------------------------------------------- teste ao vivo de regra */
    document.querySelectorAll('form.livetest').forEach(f => f.addEventListener('submit', async e => {
        e.preventDefault();
        const out = f.querySelector('.liveout');
        out.innerHTML = 'A testar…';
        const fd = new FormData(f);
        try {
            const j = await api('rule_test', { rule_id: fd.get('rule_id'), username: fd.get('username') }, 'POST');
            out.innerHTML = '<span class="badge b-' + esc(j.status) + '">' + esc(j.label) + '</span> ' +
                (j.http_code ? 'HTTP ' + esc(j.http_code) + ' · ' : '') + esc(j.ms) + ' ms ' + (j.detail ? '· ' + esc(j.detail) : '') +
                (j.url && /^https?:\/\//i.test(j.url) ? ' · <a href="' + esc(j.url) + '" target="_blank" rel="noopener noreferrer">abrir</a>' : '');
        } catch (err) { out.textContent = err.message; }
    }));
})();
