(function () {
    'use strict';
    if (window.MultiPicSingle) return;

    function installSaveHook() {
        const panel = window.Ext && Ext.getCmp('modx-panel-resource');
        if (!panel || panel._mpSingleHook) return;
        panel._mpSingleHook = true;
        let saving = false;
        panel.on('beforeSubmit', ({options}) => {
            if (saving) return false;
            const pending = [...document.querySelectorAll('.mp-single')].filter(n=>n.pendingSingle && n.pendingSingle());
            if (!pending.length) return;
            saving = true;
            Promise.all(pending.map(n=>n.prepareSingle())).then(results=>{
                saving = false;
                if (results.every(Boolean) && pending.every(n=>n.isConnected) && !panel.isDestroyed) panel.submit(options);
            },()=>{ saving = false; });
            return false;
        });
    }

    function mount(node) {
        installSaveHook();
        if (node.dataset.ready) return;
        const cfg = JSON.parse(node.dataset.single);
        const get = selector => node.querySelector(selector);
        const field = get('input');
        const clear = get('.mps-clear');
        const preview = get('.mps-preview');
        const status = get('[role=status]');
        const url = get('input[type=text]');
        url.value = field.value;
        const picker = document.createElement('input');
        picker.type = 'file';
        picker.accept = cfg.extensions.map(ext=>'.'+ext).join(',');
        if (!cfg.extensions.length) {
            get('.mps-upload').disabled = get('.mps-folder').disabled = true;
            status.textContent = 'Нет разрешённых форматов для загрузки';
        }
        let busy = false;
        let browser;

        // A typed path is relative to the media source or starts with its public prefix.
        function resolveAddress(value) {
            try {
                if (/^https?:\/\/\S+$/i.test(value)) return {src:new URL(value).href, remote:true};
                if (/^(?:\/\/|[a-z][\w+.-]*:)|\\/i.test(value)) return null;
                const base = new URL(cfg.sourceUrl || '/', location.origin);
                const root = new URL(value, base.origin);
                const file = root.pathname.startsWith(base.pathname) ? root : new URL(value, base);
                if (file.origin!==base.origin || !file.pathname.startsWith(base.pathname)) return null;
                const path = decodeURIComponent(file.pathname.slice(base.pathname.length));
                if (!path || path.split(/[\\/]/).includes('..')) return null;
                return {src:file.href, path};
            } catch (_) { return null; }
        }

        let previewValue;
        function show(bytes, value=field.value) {
            previewValue = value;
            preview.textContent = '';
            clear.disabled = busy || (!value && !field.value);
            if (!value) return;
            const address = resolveAddress(value);
            if (!address) { preview.textContent = 'Превью недоступно'; return; }
            const ext = new URL(address.src).pathname.match(/\.([a-z0-9]{1,10})$/i)?.[1].toLowerCase() || '';
            const info = document.createElement('span');
            const size = bytes ? ' · ' + (bytes >= 1048576 ? (bytes/1048576).toFixed(1)+' МБ' : Math.ceil(bytes/1024)+' КБ') : '';
            info.textContent = ext.toUpperCase() + size;
            if (/^(jpe?g|png|gif|webp|avif|bmp|ico|svg)$/.test(ext) || (address.remote && !ext)) {
                const img = new Image();
                img.referrerPolicy = 'no-referrer';
                img.alt = '';
                img.onload = () => { info.textContent = img.naturalWidth+' × '+img.naturalHeight+' px'+size; };
                img.src = address.src;
                const zoom = document.createElement('button');
                zoom.type = 'button';
                zoom.setAttribute('aria-label','Увеличить изображение');
                zoom.append(img);
                zoom.onclick = () => {
                    const dialog = document.createElement('dialog');
                    dialog.className = 'mp-preview';
                    dialog.setAttribute('aria-label','Просмотр изображения');
                    const close = document.createElement('button');
                    close.type = 'button';
                    close.className = 'mp-preview-close';
                    close.setAttribute('aria-label','Закрыть просмотр');
                    close.textContent = '×';
                    close.onclick = () => dialog.close();
                    dialog.onclick = e => { if(e.target===dialog) dialog.close(); };
                    dialog.onclose = () => dialog.remove();
                    dialog.append(close,img.cloneNode());
                    document.body.append(dialog);
                    dialog.showModal();
                };
                img.onerror = () => { zoom.remove(); info.textContent = 'Превью недоступно'+size; };
                preview.append(zoom);
            } else if (/^(mp4|mov|webm|avi|mkv|ogv|mpeg|3gp)$/.test(ext)) {
                const video = document.createElement('span');
                video.className = 'mps-video';
                video.setAttribute('aria-label','Видео');
                preview.append(video);
            }
            preview.append(info);
        }
        function change(result) {
            field.value = result.url;
            status.textContent = '';
            url.value = field.value;
            show(result.bytes);
            field.dispatchEvent(new Event('input',{bubbles:true}));
            field.dispatchEvent(new Event('change',{bubbles:true}));
            if (window.MODx && MODx.fireResourceFormChange) MODx.fireResourceFormChange();
        }
        async function send(action,key,value) {
            if (busy || !node.isConnected) return;
            busy = true;
            node.querySelectorAll('button,input[type=text]').forEach(el => el.disabled = true);
            status.textContent = action==='remote' ? 'Скачивание…' : 'Загрузка…';
            try {
                if (action==='upload') {
                    try { value=await window.MultiPic.prepareUpload(value,cfg); }
                    catch (e) { status.textContent=e.message; return; }
                }
                const body = new FormData();
                Object.entries({action,token:cfg.token,HTTP_MODAUTH:cfg.auth,[key]:value}).forEach(([k,v])=>body.append(k,v));
                const response = await fetch(cfg.connector,{method:'POST',body,credentials:'same-origin'});
                const data = await response.json();
                if (!data.success) { status.textContent = data.message; return; }
                if (node.isConnected) { change(data.object); return true; }
            } catch (_) {
                status.textContent = 'Загрузка не удалась. Проверь соединение и лимит PHP.';
            } finally {
                busy = false;
                node.querySelectorAll('button,input[type=text]').forEach(el => el.disabled = false);
                clear.disabled = !field.value && !url.value;
            }
        }
        get('.mps-upload').onclick = () => picker.click();
        function upload(files) {
            if (!files.length || busy) return;
            if (files.length!==1) { status.textContent='Перетащи один файл'; return; }
            send('upload','file',files[0]);
        }
        picker.onchange = () => { upload(picker.files); picker.value=''; };
        url.ondragover = event => {
            if (!event.dataTransfer.types.includes('Files')) return;
            event.preventDefault();
            url.classList.add('mps-drag');
        };
        url.ondragleave = () => url.classList.remove('mps-drag');
        url.ondrop = event => {
            url.classList.remove('mps-drag');
            if (!event.dataTransfer.files.length) return;
            event.preventDefault();
            event.stopPropagation();
            upload(event.dataTransfer.files);
        };
        get('.mps-folder').onclick = () => {
            if (!window.MODx || !MODx.load) { status.textContent='Файловый менеджер недоступен'; return; }
            if (browser && browser.win && !browser.win.isDestroyed) { browser.show(); return; }
            browser = MODx.load({xtype:'modx-browser',source:cfg.source,multiple:false,allowedFileTypes:cfg.extensions.join(","),
                listeners:{select:{fn:file=>{
                    if (file && !file.disabled) send('select','path',file.relativeUrl || file.url);
                }}}});
            browser.show();
        };
        url.oninput = () => {
            installSaveHook();
            clear.disabled = !url.value && !field.value;
            status.textContent = '';
            if (window.MODx && MODx.fireResourceFormChange) MODx.fireResourceFormChange();
        };
        url.onblur = () => {
            const value = url.value.trim();
            if (!busy && value!==previewValue) show(undefined, value);
        };
        url.onkeydown = e => {
            if (e.key==='Enter') e.preventDefault();
            if (e.key==='Escape') { e.stopPropagation(); url.value=field.value; url.oninput(); show(); }
        };
        node.pendingSingle = () => busy || url.value.trim()!==field.value;
        node.prepareSingle = async () => {
            if (busy) return false;
            const value=url.value.trim();
            if (!value) { change({url:''}); return true; }
            const address = resolveAddress(value);
            if (!address) {
                status.textContent='Укажи путь внутри источника файлов или ссылку http:// либо https://';
                url.focus(); return false;
            }
            return address.remote ? send('remote','url',value) : send('select','path',address.path);
        };
        clear.onclick = () => change({url:''});
        node.disposeSingle = () => {
            if (browser && browser.win && browser.win.destroy) browser.win.destroy();
            if (browser && browser.destroy) browser.destroy();
            browser = null;
        };
        node.dataset.ready = '1';
        show();
    }
    function mountAll() { document.querySelectorAll('.mp-single[data-single]').forEach(mount); }
    window.MultiPicSingle = {mountAll};
    if (document.readyState==='loading') document.addEventListener('DOMContentLoaded',mountAll);
    else mountAll();
    new MutationObserver(records=>{
        for (const record of records) for (const el of record.removedNodes) {
            if (el.nodeType!==1 || el.isConnected) continue;
            if (el.disposeSingle) el.disposeSingle();
            el.querySelectorAll('.mp-single').forEach(child=>{ if (child.disposeSingle) child.disposeSingle(); });
        }
        for (const record of records) for (const el of record.addedNodes) {
            if (el.nodeType!==1) continue;
            if (el.matches('.mp-single[data-single]')) mount(el);
            else el.querySelectorAll('.mp-single[data-single]').forEach(mount);
        }
    }).observe(document.documentElement,{childList:true,subtree:true});
})();
