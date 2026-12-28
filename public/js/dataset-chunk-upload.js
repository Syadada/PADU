(() => {
    let active = false;

    async function jsonRequest(url, options) {
        const response = await fetch(url, {
            credentials: 'same-origin',
            ...options,
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...options.headers }
        });
        let body;
        try {
            body = await response.json();
        } catch {
            throw new Error('Respons server tidak valid (HTTP ' + response.status + ').');
        }
        if (!response.ok) {
            const error = new Error(body.message || 'Unggahan gagal (HTTP ' + response.status + ').');
            error.retryable = response.status >= 500;
            throw error;
        }
        return body;
    }

    function progressPanel() {
        const panel = document.createElement('div');
        panel.setAttribute('role', 'status');
        panel.setAttribute('aria-live', 'polite');
        panel.style.cssText = 'position:fixed;right:20px;bottom:20px;z-index:99999;background:#fff;color:#172033;border:1px solid #cbd5e1;border-radius:12px;padding:16px;width:min(360px,90vw);box-shadow:0 8px 24px #0003;font:14px system-ui';
        const title = document.createElement('div');
        title.style.cssText = 'font-weight:700;overflow-wrap:anywhere;margin-bottom:8px';
        const bar = document.createElement('progress');
        bar.max = 100;
        bar.value = 0;
        bar.style.width = '100%';
        const status = document.createElement('div');
        status.style.marginTop = '6px';
        panel.append(title, bar, status);
        document.body.append(panel);
        return { panel, title, bar, status };
    }

    document.addEventListener('submit', async event => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || !form.dataset.chunkUpload) return;
        const file = form.querySelector('input[type="file"]')?.files[0];
        if (!file) return;
        event.preventDefault();
        if (active) return;
        active = true;
        const ui = progressPanel();
        ui.title.textContent = file.name;
        const token = form.querySelector('[name="_token"]')?.value;
        const headers = { 'X-CSRF-TOKEN': token };
        const source = form.querySelector('[name="source"]')?.value || 'files';
        const initUrl = form.dataset.chunkUpload;
        try {
            ui.status.textContent = 'Menyiapkan unggahan…';
            const upload = await jsonRequest(initUrl, {
                method: 'POST',
                headers: { ...headers, 'Content-Type': 'application/json' },
                body: JSON.stringify({ name: file.name, size: file.size, source })
            });
            const uploadUrl = initUrl.replace(/\/$/, '') + '/' + encodeURIComponent(upload.id);
            const chunkSize = Number(upload.chunk_size);
            if (!Number.isSafeInteger(chunkSize) || chunkSize < 1) throw new Error('Ukuran bagian tidak valid.');
            for (let offset = 0; offset < file.size;) {
                const end = Math.min(offset + chunkSize, file.size);
                let result;
                for (let attempt = 0; ; attempt++) {
                    const data = new FormData();
                    data.append('offset', String(offset));
                    data.append('chunk', file.slice(offset, end), 'chunk.bin');
                    try {
                        result = await jsonRequest(uploadUrl + '/chunk', { method: 'POST', headers, body: data });
                        break;
                    } catch (error) {
                        if (attempt >= 2 || (error.retryable === false) || (error.retryable === undefined && !(error instanceof TypeError))) throw error;
                        await new Promise(resolve => setTimeout(resolve, 1000 * (attempt + 1)));
                    }
                }
                if (Number(result.next_offset) < end || Number(result.next_offset) > file.size) throw new Error('Posisi unggahan tidak valid.');
                offset = Number(result.next_offset);
                const percent = Math.floor(offset / file.size * 100);
                ui.bar.value = percent;
                ui.status.textContent = 'Mengunggah ' + percent + '%';
            }
            ui.status.textContent = 'Memeriksa dan menyimpan berkas…';
            const result = await jsonRequest(uploadUrl + '/complete', { method: 'POST', headers });
            window.location.assign(result.redirect);
        } catch (error) {
            ui.status.textContent = 'Unggahan gagal. ' + error.message;
            const close = document.createElement('button');
            close.type = 'button';
            close.textContent = 'Tutup';
            close.style.cssText = 'margin-top:10px;text-decoration:underline;cursor:pointer';
            close.addEventListener('click', () => ui.panel.remove());
            ui.panel.append(close);
            active = false;
            form.querySelector('input[type="file"]').value = '';
        }
    }, true);
})();
