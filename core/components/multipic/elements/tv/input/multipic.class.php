<?php
require_once dirname(__DIR__,3).'/model/Compat.php';
if(!class_exists('MultiPicInputRenderBase',false))class_alias((class_exists('MODX\\Revolution\\modTemplateVarInputRender')?'MODX\\Revolution\\modTemplateVarInputRender':'modTemplateVarInputRender'),'MultiPicInputRenderBase');
if (!class_exists('MultiPicInputRender')) {
    class MultiPicInputRender extends MultiPicInputRenderBase
    {
        protected $single=false;
        public function getTemplate() { return $this->modx->getOption('core_path').'components/multipic/elements/tv/input/tpl/multipic.tpl'; }
        public function process($value,array $params=[])
        {
            $this->setPlaceholder('multipic_error','');
            require_once $this->modx->getOption('core_path').'components/multipic/model/Service.php';
            try {
                // MIGX can substitute the field ID: retrieve the original TV by name.
                $root=!empty($params['inputTVid']) ? $this->modx->getObject(\MultiPic\Compat::name($this->modx,'modTemplateVar'),(int)$params['inputTVid']) : $this->modx->getObject(\MultiPic\Compat::name($this->modx,'modTemplateVar'),['name'=>$this->tv->get('name')]);
                if (!$root) { throw new RuntimeException('Исходное TV MultiPic не найдено'); }
                $resource=$this->modx->resource;
                $rid=$resource ? (int)$resource->get('id') : 0;
                $context=$resource ? $resource->get('context_key') : 'web';
                $service=new \MultiPic\Service($this->modx);
                $cfg=$service->config($root,$context,$resource);
                $token=$service->createEditor((int)$root->get('id'),$rid,$context);
                $asset=$this->modx->getOption('assets_url').'components/multipic/';
                $uploadBytes=$cfg['max_bytes'];
                foreach(['upload_max_filesize','post_max_size'] as $setting){
                    $bytes=\MultiPic\ImageMemory::limit((string)ini_get($setting));
                    if($bytes>0)$uploadBytes=min($uploadBytes,$setting==='post_max_size'?max(0,$bytes-65536):$bytes);
                }
                $this->modx->regClientStartupScript($asset.'js/multipic.js?v=044');
                if ($this->single) {
                    require_once dirname(__DIR__,3).'/model/SingleFile.php';
                    if ($root->get('type')!=='multipicsingle' || preg_match('/^\s*[\[{]/',(string)$value))
                        throw new RuntimeException('Для одиночного файла создай отдельное TV. Старое значение сохранено.');
                    $this->modx->regClientCSS($asset.'css/single.css?v=044');
                    $this->modx->regClientStartupScript($asset.'js/single.js?v=044');
                    $this->setPlaceholder('multipic_value',(string)$value);
                    $this->setPlaceholder('multipic_config',json_encode([
                        'uploadBytes'=>$uploadBytes,'edge'=>$cfg['edge'],'quality'=>$cfg['quality'],
                        'extensions'=>\MultiPic\SingleFile::extensions($cfg),
                        'sourceUrl'=>$cfg['base_url'],
                        'token'=>$token,'source'=>$cfg['source'],'connector'=>$asset.'connector.php',
                        'auth'=>$this->modx->user->getUserToken('mgr'),'maxBytes'=>$cfg['max_bytes']
                    ],JSON_THROW_ON_ERROR));
                    return;
                }
                $data=\MultiPic\Gallery::input($value);
                $data['tv']=(int)$root->get('id');
                $data['session']=$token;
                // New editor instance: copies never share mutable gallery identifiers.
                $data['gallery']=bin2hex(random_bytes(16));
                $service->locked(function() use (&$data,$service,$token) {
                    foreach($data['items'] as &$item) {
                        $file=$service->file($item['file']);
                        if(!$file){$item['_missing']='Файл отсутствует в реестре. Удалите карточку или восстановите резервную копию.';continue;}
                        $canonical=$service->item($file);
                        $item=array_merge($item,$canonical,['title'=>(string)($item['title'] ?? ''),'alt'=>(string)($item['alt'] ?? ''),'active'=>(bool)($item['active'] ?? true)]);
                        if(!is_file($file['path']))$item['_missing']='Файл отсутствует. Можно удалить карточку или восстановить файл.';
                        elseif(!is_file($file['thumb']))$item['_missingThumb']=true;
                        $service->lease($token,$file['id']);
                    }
                    unset($item);
                });
                $this->modx->regClientCSS($asset.'css/multipic.css?multipic=044');
                $id='multipic-'.bin2hex(random_bytes(8));
                $json=json_encode(['extensions'=>array_values(array_intersect(\MultiPic\SingleFile::extensions($cfg),['jpg','jpeg','png','webp'])),'id'=>$id,'field'=>'tv'.$this->tv->get('id'),'token'=>$token,'data'=>$data,'privateThumbs'=>true,'thumbFit'=>$cfg['thumbFit'],'max'=>$cfg['max'],'edge'=>$cfg['edge'],'quality'=>$cfg['quality'],'maxBytes'=>$cfg['max_bytes'],'uploadBytes'=>$uploadBytes,'source'=>$cfg['source'],'sourceUrl'=>$cfg['base_url'],'connector'=>$asset.'connector.php','auth'=>$this->modx->user->getUserToken('mgr')],JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP|JSON_THROW_ON_ERROR);
                $this->setPlaceholder('multipic_id',$id);
                $this->setPlaceholder('multipic_assets',$asset);
                $this->setPlaceholder('multipic_config',$json);
                $this->setPlaceholder('multipic_value',json_encode($data,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
            } catch (Throwable $e) {
                $message=$e instanceof InvalidArgumentException || $e instanceof JsonException ? 'В поле сохранены данные другого формата. Для MultiPic используйте новое поле MIGX или перенесите прежние данные. Содержимое сохранено без изменений.' : $e->getMessage();
                $this->setPlaceholder('multipic_error',$message);
            }
        }
    }
}
return 'MultiPicInputRender';
