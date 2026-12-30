(function (root) {
    'use strict';
    const natural = (a, b) => a.name.localeCompare(b.name, undefined, {numeric:true, sensitivity:'base'});
    function select(items, parity='all', offset=0, limit=0) {
        const rows = items.filter(x=>x.active).map((x,i)=>({...x,idx:i+1})).filter(x=>parity==='all'||(parity==='odd'?x.idx%2:!(x.idx%2)));
        return rows.slice(offset,limit>0?offset+limit:undefined);
    }
    function fitImage(width,height,edge) {
        const scale=edge>0?Math.min(1,edge/Math.max(width,height)):1;
        return {width:Math.max(1,Math.round(width*scale)),height:Math.max(1,Math.round(height*scale))};
    }
    function limitsText(cfg) {
        if(!Number.isFinite(cfg.maxBytes))return '';
        const number=n=>n.toLocaleString('ru-RU',{maximumFractionDigits:2});
        let text='Максимальный размер файла — до '+number(cfg.maxBytes/1048576)+' МБ.';
        if(Number.isFinite(cfg.uploadBytes)&&cfg.uploadBytes<cfg.maxBytes)text+=' С компьютера: до '+number(cfg.uploadBytes/1048576)+' МБ.';
        return text;
    }
    async function prepareImage(file,edge,quality,env=root) {
        if(!(edge>0))return file;
        const url=env.URL.createObjectURL(file);
        try {
            const img=new env.Image();
            await new Promise((resolve,reject)=>{img.onload=resolve;img.onerror=()=>reject(Error('Браузер не смог прочитать изображение'));img.src=url;});
            const size=fitImage(img.naturalWidth,img.naturalHeight,edge);
            if(size.width===img.naturalWidth&&size.height===img.naturalHeight)return file;
            const canvas=env.document.createElement('canvas');canvas.width=size.width;canvas.height=size.height;
            try {
                const ctx=canvas.getContext('2d');if(!ctx)throw Error('Обработка изображений в браузере недоступна');
                ctx.drawImage(img,0,0,size.width,size.height);
                const blob=await new Promise(resolve=>canvas.toBlob(resolve,file.type,quality/100));
                if(!blob || blob.type!==file.type)throw Error('Браузер не поддерживает сохранение этого формата');
                return new env.File([blob],file.name,{type:blob.type,lastModified:file.lastModified});
            }finally{canvas.width=1;canvas.height=1;}
        }finally{env.URL.revokeObjectURL(url);}
    }
    async function prepareUpload(file,cfg) {
        if(file.size>cfg.maxBytes)throw Error('Превышен лимит MODX — '+cfg.maxBytes+' байт');
        const ext=file.name.split('.').pop().toLowerCase();
        if(cfg.extensions&&!cfg.extensions.includes(ext))throw Error('Тип файла не разрешён для этого поля');
        const mime={jpg:'image/jpeg',jpeg:'image/jpeg',png:'image/png',webp:'image/webp'}[ext];
        if(cfg.edge>0 && mime && file.type===mime) {
            // Animated formats must reach the server intact.
            const header=ext==='png'||ext==='webp' ? await file.slice(0,65536).text() : '';
            if(!header.includes('acTL')&&!header.includes('ANIM')) {
                try { file=await prepareImage(file,cfg.edge,cfg.quality); }
                catch (_) { /* GD handles unsupported browser codecs. */ }
            }
        }
        if(file.size>cfg.uploadBytes)throw Error('Размер файла превышает лимит загрузки сервера');
        return file;
    }
    if (typeof module !== 'undefined') module.exports={natural,select,fitImage,prepareImage,limitsText};
    if (!root.document || root.MultiPic) return;
    const instances=new Set();

    const tokens=new Set();
    function pendingWithin(container){return [...instances].some(x=>document.contains(x.node)&&(!container||container.contains(x.node))&&(x.running||x.queue.length));}
    function waitMessage(){if(root.Ext&&Ext.Msg)Ext.Msg.alert('MultiPic','Дождитесь завершения загрузки изображений.');else alert('Дождитесь завершения загрузки изображений.');}
    function installFormHooks(){
        if(!root.Ext)return;
        const panel=Ext.getCmp('modx-panel-resource');
        if(panel&&!panel._multipicHooks){
            panel._multipicHooks=true;
            panel.on('beforeSubmit',function(o){
                if(pendingWithin()){waitMessage();return false;}
                const form=o.form||panel.getForm();
                form.baseParams=form.baseParams||{};
                form.baseParams.multipic_tokens=JSON.stringify([...tokens]);
            });
        }
        // MIGX saves through doSubmit(), not the resource panel beforeSubmit event.
        // Wrap only existing window instances containing our editor; do not modify global MIGX prototypes.
        for(const editor of instances){
            const node=editor.node.closest('.x-window');
            const win=node&&Ext.getCmp(node.id);
            if(!win||win._multipicHooks||typeof win.doSubmit!=='function')continue;
            win._multipicHooks=true;
            const original=win.doSubmit;
            win.doSubmit=function(){if(pendingWithin(node)){waitMessage();return false;}return original.apply(this,arguments);};
        }
    }
    const el=(tag,cls,text)=>{const n=document.createElement(tag);if(cls)n.className=cls;if(text!==undefined)n.textContent=text;return n;};
    function button(label, callback, cls='') {const b=el('button',cls,label);b.type='button';b.addEventListener('click',callback);return b;}
    function iconButton(label,cls,callback) {
        const b=button('',callback,cls);
        b.title=label;
        b.setAttribute('aria-label',label);
        return b;
    }
    function visibility(visible,callback) {
        const b=iconButton(visible?'Скрыть':'Показать','mp-eye',callback);
        b.innerHTML='<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M2 12s4-7 10-7 10 7 10 7-4 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/>'+(visible?'<path d="m3 3 18 18"/>':'')+'</svg>';
        return b;
    }
    class Editor {
        constructor(node,cfg) {
            node.classList.toggle('mp-contain',cfg.thumbFit==='contain');
            this.node=node;this.cfg=cfg;this.items=cfg.data.items;this.selected=new Set();this.queue=[];this.running=0;this.editing=null;this.thumbs=new Map();this.thumbQueue=[];this.thumbRunning=0;this.disposed=false;
            this.field=node.previousElementSibling;
            if (!this.field || this.field.name!==cfg.field) this.field=document.getElementById(cfg.field);
            this.node.addEventListener('dragover',e=>{if(e.dataTransfer.types.includes('Files')){e.preventDefault();this.node.classList.add('mp-over');}});
            this.node.addEventListener('dragleave',()=>this.node.classList.remove('mp-over'));
            this.node.addEventListener('drop',e=>{if(e.dataTransfer.files.length){e.preventDefault();this.node.classList.remove('mp-over');this.addFiles([...e.dataTransfer.files]);}});
            this.render(); this.registerToken();
            this.timer=setInterval(()=>{if(!document.contains(this.node)){clearInterval(this.timer);this.disposed=true;for(const value of this.thumbs.values())if(value.url)URL.revokeObjectURL(value.url);if(this.browser){if(this.browser.win&&this.browser.win.destroy)this.browser.win.destroy();if(this.browser.destroy)this.browser.destroy();this.browser=null;}instances.delete(this);tokens.delete(this.cfg.token);const f=document.querySelector('input[name="multipic_tokens"]');if(f)f.value=JSON.stringify([...tokens]);return;}this.request('heartbeat',{files:JSON.stringify(this.items.map(x=>x.file).filter(Boolean))}).then(result=>{if(result.files){for(const item of this.items){const canonical=result.files[item.file];if(canonical)Object.assign(item,canonical);}this.cfg.data.items=this.items.filter(x=>!x._pending&&!x._error).map(({_file,_path,_url,_prepared,_pending,_error,_missing,_missingThumb,name,...x})=>x);this.field.value=JSON.stringify(this.cfg.data);}if(this.sessionError){this.sessionError='';this.render();}}).catch(e=>{this.sessionError=e.message;this.render();});},60000);
            instances.add(this);installFormHooks();
        }
        registerToken() {
            // One top-level hidden field, included in normal MODX resource form submission.
            tokens.add(this.cfg.token);
            const form=document.getElementById('modx-resource-form') || this.node.closest('form');
            if(!form)return;
            let field=form.querySelector('input[name="multipic_tokens"]');
            if(!field){field=el('input');field.type='hidden';field.name='multipic_tokens';field.value='[]';form.append(field);}
            const values=JSON.parse(field.value);if(!values.includes(this.cfg.token)){values.push(this.cfg.token);field.value=JSON.stringify(values);}
        }
        async request(action,extra={}) {
            const form=new FormData();Object.entries({action,token:this.cfg.token,HTTP_MODAUTH:this.cfg.auth,...extra}).forEach(([k,v])=>form.append(k,v));
            const r=await fetch(this.cfg.connector,{method:'POST',body:form,credentials:'same-origin'});
            let data;try{data=await r.json();}catch(e){throw Error('Сервер вернул некорректный ответ');}
            if(!r.ok||!data.success){const error=Error((data.message||'Ошибка запроса')+(data.request?' (код '+data.request+')':''));error.code=data.code;throw error;}return data.object;
        }
        thumbnail(image,item) {
            let entry=this.thumbs.get(item.file);
            if(!entry){
                entry={images:[],url:null};this.thumbs.set(item.file,entry);
                this.thumbQueue.push({item,entry});this.pumpThumbs();
            }
            if(entry.url)image.src=entry.url;else entry.images.push(image);
        }
        pumpThumbs() {
            while(!this.disposed&&this.thumbRunning<2&&this.thumbQueue.length){
                const {item,entry}=this.thumbQueue.shift();this.thumbRunning++;
                const form=new FormData();Object.entries({action:'thumbnail',token:this.cfg.token,HTTP_MODAUTH:this.cfg.auth,file:item.file}).forEach(([k,v])=>form.append(k,v));
                fetch(this.cfg.connector,{method:'POST',body:form,credentials:'same-origin'}).then(r=>{if(!r.ok)throw Error('thumbnail');return r.blob();}).then(blob=>{
                    if(this.disposed)return;entry.url=URL.createObjectURL(blob);for(const image of entry.images)image.src=entry.url;entry.images=[];
                }).catch(()=>{for(const image of entry.images)image.src=item.url;entry.images=[];this.thumbs.delete(item.file);}).finally(()=>{this.thumbRunning--;this.pumpThumbs();});
            }
        }
        save() {
            this.cfg.data.items=this.items.filter(x=>!x._pending&&!x._error).map(({_file,_path,_url,_prepared,_pending,_error,_missing,_missingThumb,name,...x})=>x);
            this.field.value=JSON.stringify(this.cfg.data);
            this.field.dispatchEvent(new Event('change',{bubbles:true}));
            installFormHooks();
            if(root.Ext){const f=Ext.getCmp(this.cfg.field);if(f){f.setValue(this.field.value);f.fireEvent('change',f,this.field.value);}}
            if(root.MODx&&MODx.fireResourceFormChange)MODx.fireResourceFormChange();
        }
        addFiles(files) {
            files.sort(natural);
            // Keep all candidates in queue; duplicates/errors do not consume a free slot.
            for(const file of files)this.queue.push({_file:file,name:file.name});
            this.pump();
        }
        pump() {
            while(this.running<2&&this.queue.length) {
                const count=this.items.filter(x=>!x._error).length;
                if(count>=this.cfg.max){
                    if(this.running)return;
                    this.notice='Не добавлены из-за лимита: '+this.queue.map(x=>x.name).join(', ');this.queue=[];this.render();return;
                }
                const candidate=this.queue.shift();const item={id:'pending-'+Math.random().toString(36).slice(2),active:true,_pending:true,...candidate};
                this.items.push(item);this.running++;this.render();this.run(item);
            }
        }
        async run(item) {
            try {
                if(item._file && !item._prepared) {
                    const result=await prepareUpload(item._file,this.cfg);
                    if(!this.items.includes(item))return;
                    if(result!==item._file)item._prepared=result;
                }
                let uploaded;
                try{uploaded=await this.request(item._prepared?'upload':(item._path?'import':'upload'),item._prepared?{file:item._prepared}:(item._path?{path:item._path}:{file:item._file}));}
                catch(error){
                    if(item._prepared || error.code!=='multipic_memory' || !(this.cfg.edge>0))throw error;
                    let original=item._file;
                    if(!original && item._url && root.location){
                        const url=new URL(item._url,root.location.href);
                        if(url.origin!==root.location.origin)throw error;
                        const response=await fetch(url.href,{credentials:'same-origin'});if(!response.ok)throw error;
                        const blob=await response.blob();original=new root.File([blob],item.name,{type:blob.type});
                    }
                    if(!original)throw error;
                    const prepared=await prepareUpload(original,this.cfg);
                    if(prepared===original)throw error;
                    if(!this.items.includes(item))return;
                    item._prepared=prepared;
                    this.notice='Большое изображение уменьшено в браузере до '+this.cfg.edge+' px. Исходный файл сохранён.';
                    uploaded=await this.request('upload',{file:prepared});
                }
                if(!this.items.includes(item))return;
                if(this.items.some(x=>x!==item&&x.file===uploaded.file)){this.items.splice(this.items.indexOf(item),1);this.notice='Уже добавлено: '+item.name;}
                else {Object.assign(item,uploaded,{_pending:false,_error:null});delete item._file;delete item._path;delete item._url;delete item._prepared;}
                this.save();
            }catch(e){if(this.items.includes(item)){item._pending=false;item._error=e.message;}}
            finally{this.running--;this.render();this.pump();}
        }
        importFile() {
            if(!root.MODx||!MODx.load){this.notice='Файловый менеджер MODX недоступен';this.render();return;}
            if(this.browser && this.browser.win && !this.browser.win.isDestroyed){this.browser.show();return;}
            const browser=MODx.load({xtype:'modx-browser',source:this.cfg.source,allowedFileTypes:(this.cfg.extensions||['jpg','jpeg','png','webp']).join(','),multiple:true,
                listeners:{select:{fn:data=>{
                    const view=browser.win&&browser.win.view;
                    const records=view&&view.getSelectedRecords?view.getSelectedRecords():[];
                    const files=records.length?records.map(r=>r.data):[data];
                    for(const f of files)if(f&&!f.disabled){
                        const originalUrl=f.relativeUrl&&this.cfg.sourceUrl?this.cfg.sourceUrl+f.relativeUrl.replace(/^\/+/, '').split('/').map(encodeURIComponent).join('/'):(f.fullRelativeUrl||f.url);
                        this.queue.push({_path:f.relativeUrl||f.url,_url:originalUrl,name:f.name||f.relativeUrl||'image'});
                    }
                    this.pump();
                },scope:this}}});
            if(!browser || typeof browser.show!=='function'){this.notice='Не удалось открыть файловый браузер. Обновите страницу менеджера.';this.render();return;}
            this.browser=browser;
            const view=browser.win&&browser.win.view;
            if(view){view.multiSelect=true;view.singleSelect=false;}
            browser.show();
        }
        remove(ids){this.items=this.items.filter(x=>!ids.has(x.id));this.selected.clear();this.editing=null;this.save();this.render();}
        render() {
            this.node.replaceChildren();
            const toolbar=el('div','mp-toolbar');
            const input=el('input');input.type='file';input.multiple=true;input.accept=this.cfg.extensions?this.cfg.extensions.map(x=>'.'+x).join(','):'image/jpeg,image/png,image/webp';input.hidden=true;
            input.addEventListener('change',()=>{this.addFiles([...input.files]);input.value='';});
            const uploads=el('div','mp-uploads');uploads.append(iconButton('Загрузить с компьютера','mps-upload',()=>input.click()),
                iconButton('Выбрать на сервере','mps-folder',()=>this.importFile()));
            toolbar.append(uploads,el('span','mp-drop','Перетащи изображения сюда'),el('span','mp-count',this.items.filter(x=>!x._error).length+' / '+this.cfg.max),input);
            const help=el('details','mp-help');
            const summary=el('summary','','i');
            summary.setAttribute('aria-label','Как работать с галереей');
            help.append(summary);
            help.addEventListener('mouseenter',()=>{if(matchMedia('(hover:hover)').matches)help.open=true;});
            help.addEventListener('mouseleave',()=>{if(matchMedia('(hover:hover)').matches)help.open=false;});
            help.addEventListener('keydown',e=>{if(e.key==='Escape')help.open=false;});
            toolbar.append(help);
            this.node.append(toolbar);
            const grid=el('div','mp-grid');this.node.append(grid);
            this.items.forEach((item,index)=>{
                const card=el('div','mp-card'+(!item.active?' mp-hidden':'')+(this.selected.has(item.id)?' mp-selected':''));card.dataset.id=item.id;
                const pic=el('div','mp-pic');
                if(!item._missing&&(item.thumb||item.url)){const image=el('img');if(this.cfg.privateThumbs&&item.file)this.thumbnail(image,item);else image.src=item._missingThumb?item.url:(item.thumb||item.url);image.alt=item.alt||'';image.loading='lazy';image.addEventListener('click',()=>this.preview(item));pic.append(image);}
                const check=el('input','mp-check');check.type='checkbox';check.checked=this.selected.has(item.id);check.setAttribute('aria-label','Выбрать изображение '+(index+1));check.addEventListener('change',()=>{check.checked?this.selected.add(item.id):this.selected.delete(item.id);this.render();});pic.append(check);
                pic.append(visibility(item.active,()=>{item.active=!item.active;this.save();this.render();}));
                if(item._missing)pic.append(el('div','mp-error',item._missing));
                if(item._pending)pic.append(el('span','mp-state','Загрузка…'));
                if(item._error){const error=el('div','mp-error',item._error);error.append(button('Повторить',()=>{if(this.running>=2)return;if(this.items.filter(x=>!x._error).length>=this.cfg.max){this.notice='Достигнут лимит изображений';this.render();return;}item._error=null;item._pending=true;this.running++;this.render();this.run(item);}));pic.append(error);}
                const footer=el('div','mp-footer');
                const drag=iconButton('Переместить','mp-drag',()=>{});drag.title='Перетащить; стрелки влево/вправо меняют порядок';drag.setAttribute('aria-label',drag.title);drag.draggable=true;
                drag.addEventListener('keydown',e=>{if(e.key==='ArrowLeft'||e.key==='ArrowRight'){e.preventDefault();const target=this.items[index+(e.key==='ArrowLeft'?-1:1)];if(target)this.move(item.id,target.id);}});
                drag.addEventListener('dragend',()=>{if(this.dropMarker)this.dropMarker.remove();});
                drag.addEventListener('dragstart',e=>{e.dataTransfer.setData('text/multipic',item.id);e.dataTransfer.effectAllowed='move';});
                // Native touch scroll stays intact; pointer sorting starts only on this handle.
                drag.addEventListener('pointerdown',e=>{if(e.pointerType==='mouse')return;e.preventDefault();drag.setPointerCapture(e.pointerId);this.touchId=item.id;});
                drag.addEventListener('pointerup',e=>{if(!this.touchId)return;const target=document.elementFromPoint(e.clientX,e.clientY);const dest=target&&target.closest('.mp-card');if(dest&&this.node.contains(dest))this.move(this.touchId,dest.dataset.id);this.touchId=null;});
                drag.addEventListener('pointercancel',()=>{this.touchId=null;});
                card.addEventListener('dragover',e=>{if(e.dataTransfer.types.includes('text/multipic')){e.preventDefault();if(!this.dropMarker){this.dropMarker=el('div','mp-insert');this.dropMarker.addEventListener('dragover',e=>e.preventDefault());this.dropMarker.addEventListener('drop',e=>{e.preventDefault();this.moveBefore(e.dataTransfer.getData('text/multipic'),this.dropMarker.dataset.before);});}const after=e.clientX>card.getBoundingClientRect().left+card.getBoundingClientRect().width/2;this.dropMarker.dataset.before=after?(this.items[index+1]?.id||''):item.id;grid.insertBefore(this.dropMarker,after?card.nextSibling:card);}});
                card.addEventListener('drop',e=>{const from=e.dataTransfer.getData('text/multipic');if(from){e.preventDefault();this.moveBefore(from,item.id);}});
                const edit=iconButton('Название и ALT','mp-edit',()=>{this.editing=this.editing===item.id?null:item.id;this.render();});edit.title='Название и ALT';edit.setAttribute('aria-label',edit.title);
                const del=iconButton('Удалить','mps-clear',()=>this.remove(new Set([item.id])));del.title='Удалить';del.setAttribute('aria-label',del.title);
                footer.append(drag,edit,del);card.append(pic,footer);grid.append(card);
            });
            const current=this.items.find(x=>x.id===this.editing);
            if(current){const panel=el('div','mp-meta');for(const [key,label]of [['title','Название'],['alt','ALT']]){const wrap=el('label','',label);const field=el('input');field.type='text';field.value=current[key]||'';field.placeholder='Необязательно';field.maxLength=1000;field.addEventListener('input',()=>{current[key]=field.value;this.save();});wrap.append(field);panel.append(wrap);}panel.append(iconButton('Закрыть','mp-close',()=>{this.editing=null;this.render();}));this.node.append(panel);}
            if(this.selected.size){const bulk=el('div','mp-bulk');bulk.append(el('span','','Выбрано: '+this.selected.size));for(const active of [true,false])bulk.append(visibility(!active,()=>{this.items.filter(x=>this.selected.has(x.id)).forEach(x=>x.active=active);this.save();this.render();}));bulk.append(iconButton('Удалить','mps-clear',()=>this.remove(this.selected)));this.node.append(bulk);}
            if(this.sessionError)this.node.append(el('div','mp-notice',this.sessionError));
            if(this.notice)this.node.append(el('div','mp-notice',this.notice));
            help.append(el('div','mp-tip','Меняй порядок стрелками на клавиатуре или перетаскивай за значок со стрелками. На сервере: Ctrl/⌘ или Shift для выбора нескольких файлов. Изменения сохраняются вместе с ресурсом.'));
            const limits=limitsText(this.cfg);if(limits)help.lastElementChild.append(el('div','mp-limits',limits));
        }
        moveBefore(from,to){if(this.dropMarker)this.dropMarker.remove();if(from===to)return;const a=this.items.findIndex(x=>x.id===from);let b=to?this.items.findIndex(x=>x.id===to):this.items.length;if(a<0||b<0)return;const [item]=this.items.splice(a,1);if(a<b)b--;this.items.splice(b,0,item);this.save();this.render();}
        move(from,to){if(from===to)return;const a=this.items.findIndex(x=>x.id===from),b=this.items.findIndex(x=>x.id===to);if(a<0||b<0)return;const [item]=this.items.splice(a,1);this.items.splice(b,0,item);this.save();this.render();}
        preview(item) {
            const photos=this.items.filter(x=>!x._missing && (x.url || x.thumb));
            let index=photos.indexOf(item);
            if(index<0)return;
            const dialog=el('dialog','mp-preview');
            dialog.setAttribute('aria-label','Просмотр изображения');
            const image=el('img');
            const close=button('×',()=>dialog.close(),'mp-preview-close');
            close.title='Закрыть';
            close.setAttribute('aria-label','Закрыть просмотр');
            dialog.append(close,image);
            const counter=el('span','mp-position');
            counter.setAttribute('aria-live','polite');
            function show(step) {
                index=(index+step+photos.length)%photos.length;
                const current=photos[index];
                image.alt=current.alt || current.title || 'Фото '+(index+1);
                image.src=current.url || current.thumb;
                counter.textContent=(index+1)+' / '+photos.length;
            }
            if(photos.length>1){
                const nav=el('div','mp-preview-nav');
                nav.append(iconButton('Предыдущее фото','mp-prev',()=>show(-1)),counter,
                    iconButton('Следующее фото','mp-next',()=>show(1)));
                dialog.append(nav);
                dialog.addEventListener('keydown',e=>{
                    if(e.altKey || e.ctrlKey || e.metaKey)return;
                    if(e.key!=='ArrowLeft' && e.key!=='ArrowRight')return;
                    e.preventDefault();
                    e.stopPropagation();
                    show(e.key==='ArrowLeft'?-1:1);
                });
                let start;
                image.addEventListener('touchstart',e=>{
                    start=e.touches.length===1?e.touches[0]:null;
                },{passive:true});
                image.addEventListener('touchcancel',()=>{start=null;});
                image.addEventListener('touchend',e=>{
                    if(!start)return;
                    const dx=e.changedTouches[0].clientX-start.clientX;
                    const dy=e.changedTouches[0].clientY-start.clientY;
                    start=null;
                    if(Math.abs(dx)>=40 && Math.abs(dx)>Math.abs(dy))show(dx<0?1:-1);
                });
            }
            show(0);
            dialog.onclick=e=>{if(e.target===dialog)dialog.close();};
            dialog.addEventListener('close',()=>dialog.remove());
            document.body.append(dialog);
            dialog.showModal();
        }
    }
    root.MultiPic={prepareUpload,mountAll(){installFormHooks();document.querySelectorAll('[data-multipic-config]').forEach(node=>{if(node.dataset.mounted)return;node.dataset.mounted='1';try{new Editor(node,JSON.parse(node.dataset.multipicConfig));}catch(e){node.textContent='MultiPic: '+e.message;}});}};
    document.addEventListener('DOMContentLoaded',()=>root.MultiPic.mountAll());
    new MutationObserver(()=>root.MultiPic.mountAll()).observe(document.documentElement,{childList:true,subtree:true});
    // Capture save clicks, including Ext buttons, before the form can be submitted.
    document.addEventListener('click',e=>{if(!pendingWithin())return;const target=e.target.closest('button,a,.x-btn');if(target&&(/сохран|save/i.test(target.textContent)||/save/i.test(target.id))){e.preventDefault();e.stopImmediatePropagation();waitMessage();}},true);
    root.addEventListener('beforeunload',e=>{if(pendingWithin()){e.preventDefault();e.returnValue='';}});
})(typeof window!=='undefined'?window:globalThis);
