<div id="tv-input-properties-form{$tv|default}"></div>
<script>
{literal}
(function(){
var multipicChanged=function(){var p=Ext.getCmp('modx-panel-tv');if(p)p.markDirty();};
function toggle(key,label,enabled,help){
    return [
        {xtype:'hidden',name:'inopt_'+key,id:'inopt_'+key,value:enabled?'1':'0'},
        {xtype:'checkbox',fieldLabel:label,checked:enabled,mpHint:help,listeners:{
            check:function(field,value){
                Ext.getCmp('inopt_'+key).setValue(value?'1':'0');
                multipicChanged();
            }
        }}
    ];
}
var panel=MODx.load({xtype:'panel',layout:'form',renderTo:'tv-input-properties-form{/literal}{$tv|default}{literal}',labelWidth:220,
 items:[
{/literal}{if !$multipic_single}{literal}
 {xtype:'numberfield',mpHint:'От 1 до 1000 изображений на галерею.',fieldLabel:'Максимум изображений',name:'inopt_maxFiles',id:'inopt_maxFiles',allowDecimals:false,minValue:1,maxValue:1000,listeners:{change:multipicChanged},value:{/literal}{$params.maxFiles|default:30}{literal}},
{/literal}{/if}{literal}
 {xtype:'textfield',mpHint:'Относительно источника файлов. Например, projects/{context}/{tv}/{id}/. Также доступен {parent}. До первого сохранения ID — new, родитель — 0. Галерея сама добавит ID в конец пути.',fieldLabel:'Папка загрузки',name:'inopt_folder',id:'inopt_folder',width:350,listeners:{change:multipicChanged},value:{/literal}'{$params.folder|default:"multipic/"|escape:"javascript"}'{literal}},
 ...toggle('autoFolder','Определять папку по расширению',{/literal}{if ($params.autoFolder|default:'0') == '1'}true{else}false{/if}{literal},'Внутри папки загрузки появятся подпапки по типу файла. Например, img для фото и video для видео. Только для новых загрузок.'),
{/literal}{if $multipic_single}{literal}
 ...toggle('relativePath','Сохранять путь относительно источника',{/literal}{if ($params.relativePath|default:'0') == '1'}true{else}false{/if}{literal},'Включи, если шаблон сам добавляет адрес источника. Уже сохранённые значения не меняются.'),
 ...toggle('allowJs','Разрешить JS',{/literal}{if ($params.allowJs|default:'0') == '1'}true{else}false{/if}{literal},'Только для доверенных редакторов. Разрешения MODX и источника остаются обязательными.'),
 ...toggle('allowCss','Разрешить CSS и SCSS',{/literal}{if ($params.allowCss|default:'0') == '1'}true{else}false{/if}{literal},'Только для доверенных редакторов. Для CSS и SCSS используется общая папка css.'),
{/literal}{/if}{literal}
 {xtype:'textfield',mpHint:'Например, house-{id}-{name}. {name} — исходное имя без расширения. Уникальный суффикс и расширение добавятся автоматически. Пусто — стандартное имя.',fieldLabel:'Шаблон имени файла',name:'inopt_filename',id:'inopt_filename',width:350,listeners:{change:multipicChanged},value:{/literal}'{$params.filename|default:""|escape:"javascript"}'{literal}},
 {xtype:'textfield',mpHint:'Через запятую без точек, например jpg,jpeg,png,webp. Список только сужает разрешения MODX и источника. Пусто — без дополнительных ограничений.',fieldLabel:'Разрешённые расширения',name:'inopt_extensions',id:'inopt_extensions',width:350,listeners:{change:multipicChanged},value:{/literal}'{$params.extensions|default:""|escape:"javascript"}'{literal}},
{/literal}{if !$multipic_single}{literal}
 {xtype:'combo',mpHint:'Cover заполняет рамку, Contain показывает всё изображение.',fieldLabel:'Миниатюры в галерее',name:'inopt_thumbFit',hiddenName:'inopt_thumbFit',id:'inopt_thumbFit',
   width:350,mode:'local',triggerAction:'all',editable:false,forceSelection:true,
   store:[['cover','Cover — заполнить рамку'],['contain','Contain — показать целиком']],
   value:'{/literal}{if ($params.thumbFit|default:'cover') == 'contain'}contain{else}cover{/if}{literal}',
   listeners:{select:multipicChanged,change:multipicChanged}}
{/literal}{/if}{literal}
 ]});
panel.items.each(function(field){
    if (!field.mpHint) return;
    var label=field.getEl().dom.closest('.x-form-item').querySelector('.x-form-item-label');
    if (!label) return;
    var btn=document.createElement('button');
    btn.type='button';
    btn.className='jrm-info';
    btn.textContent='i';
    btn.setAttribute('aria-label',field.mpHint);
    btn.onclick=function(e){e.preventDefault();e.stopPropagation();};
    label.appendChild(btn);
    if (window.JRManagerHint) window.JRManagerHint(btn,function(){return field.mpHint;});
    else {
        btn.title=field.mpHint;
        btn.style.cssText='margin-left:5px;border:1px solid currentColor;border-radius:50%;width:16px;height:16px;padding:0;background:transparent;color:#60718e;font:12px/14px sans-serif;cursor:help';
    }
});
})();
{/literal}
</script>
