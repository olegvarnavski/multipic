<?php
require_once __DIR__.'/multipic.class.php';
if (!class_exists('MultiPicSingleInputRender',false)) {
    class MultiPicSingleInputRender extends MultiPicInputRender
    {
        protected $single=true;
        public function getTemplate() { return __DIR__.'/tpl/single.tpl'; }
    }
}
return 'MultiPicSingleInputRender';
