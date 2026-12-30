{if $multipic_error}
<input type="hidden" id="tv{$tv->id}" name="tv{$tv->id}" value="{$tv->value|escape}" />
<div role="alert">{$multipic_error|escape}</div>
{else}
<div class="mp-single" data-single="{$multipic_config|escape}">
  <div class="mps-row">
    <input type="hidden" id="tv{$tv->id}" name="tv{$tv->id}" value="{$multipic_value|escape}" />
    <input type="text" autocomplete="off" aria-label="Адрес файла" placeholder="Вставь ссылку или выбери файл" title="Ссылка загрузится при сохранении ресурса" />
    <button type="button" class="mps-upload" title="Загрузить с компьютера" aria-label="Загрузить с компьютера"></button>
    <button type="button" class="mps-folder" title="Выбрать на сервере" aria-label="Выбрать на сервере"></button>
    <button type="button" class="mps-clear" title="Убрать из поля, оставив файл на диске" aria-label="Очистить поле"></button>
  </div>
  <div role="status"></div>
  <div class="mps-preview"></div>
</div>
<script>if (window.MultiPicSingle) window.MultiPicSingle.mountAll();</script>
{/if}
