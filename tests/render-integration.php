<?php
if(getenv('MULTIPIC_TEST_SITE')!=='1')throw new RuntimeException('Disposable CI site required');
require $argv[1];if(is_file(MODX_CORE_PATH.'vendor/autoload.php'))require_once MODX_CORE_PATH.'vendor/autoload.php';
if(class_exists('MODX\\Revolution\\modX'))$modx=new \MODX\Revolution\modX();else{require_once MODX_CORE_PATH.'model/modx/modx.class.php';$modx=new modX();}
$modx->initialize('mgr');$modx->user=$modx->getObject(coreClass('modUser'),['username'=>'multipic-ci']);
$tv=$modx->getObject(coreClass('modTemplateVar'),['name'=>'multipicCiGallery']);
$modx->resource=$modx->getObject(coreClass('modResource'),['pagetitle'=>'MultiPic CI']);
function coreClass($name){global $modx;if(!($modx instanceof \MODX\Revolution\modX))return $name;if(strpos($name,'sources.')===0)return 'MODX\\Revolution\\Sources\\'.substr($name,8);return 'MODX\\Revolution\\'.$name;}
if(!$tv || !$modx->resource)throw new RuntimeException('Missing integration fixtures');
$propertiesAction=class_exists('MODX\\Revolution\\modX')?'MODX\\Revolution\\Processors\\Element\\TemplateVar\\Renders\\GetInputProperties':'element/tv/renders/getinputproperties';
$r=$modx->runProcessor($propertiesAction,['type'=>'multipic','tv'=>$tv->get('id')]);
$properties=$r->getResponse();if(is_array($properties))$properties=json_encode($properties);
if(strpos((string)$properties,'inopt_folder')===false)throw new RuntimeException('TV properties renderer not found');
function checkSourceOptions($properties, $tv, $service) {
    if (strpos($properties,'modx-combo-source')!==false || strpos($properties,'inopt_mediaSource')!==false)
        throw new RuntimeException('Unexpected TV source override');
    $props=$tv->get('input_properties');
    $tv->set('input_properties',['mediaSource'=>2147483647]+$props);
    $cfg=$service->config($tv,'web');
    $tv->set('input_properties',$props);
    if ($cfg['source']!==(int)$tv->getSource('web')->get('id') || $cfg['folder']!==$props['folder'])
        throw new RuntimeException('TV context source or relative folder ignored');
}
$modx->lexicon->load('ru:multipic:default');
foreach(['folder','max_files','chunks_path'] as $key) {
    if(!$modx->lexicon->exists('setting_multipic.'.$key,'ru') || !$modx->lexicon->exists('setting_multipic.'.$key.'_desc','ru'))throw new RuntimeException('Russian setting label or help missing: '.$key);
}
require_once MODX_CORE_PATH.'components/multipic/model/Service.php';
$service=new MultiPic\Service($modx);
checkSourceOptions((string)$properties,$tv,$service);
if (strpos($properties,'inopt_maxFiles')===false) throw new RuntimeException('Gallery limit missing');
echo "PASS: installed TV settings, Russian help and source selection\n";
$html=$tv->renderInput($modx->resource);
if(strpos($html,'data-multipic-config')===false || strpos($html,'multipic-error')!==false)throw new RuntimeException('TV input renderer failed: '.$html);
echo "PASS: installed TV input renders gallery and configuration\n";
// MIGX changes the synthetic DOM ID while retaining inputTVid of the original TV.
$rootId=$tv->get('id');$tv->_fieldMeta['id']['phptype']='string';$tv->set('id','migx_7_1');
$html=$tv->getRender(['inputTVid'=>$rootId],'{"type":"multipic","version":1,"items":[]}',$tv->getRenderDirectories('OnTVInputRenderList','input'),'input',null,'multipic');
if(strpos($html,'tvmigx_7_1')===false || strpos($html,'data-multipic-config')===false)throw new RuntimeException('MIGX synthetic TV ID rendering failed: '.$html);
echo "PASS: MIGX inputTVid and synthetic field ID render through installed TV\n";
foreach(['[]','{}','null','""','',json_encode('{"type":"multipic","version":1,"items":[]}')] as $emptyValue) {
 $html=$tv->getRender(['inputTVid'=>$rootId],$emptyValue,$tv->getRenderDirectories('OnTVInputRenderList','input'),'input',null,'multipic');
 if(strpos($html,'data-multipic-config')===false || strpos($html,'multipic-error')!==false)throw new RuntimeException('MIGX empty/quoted input renderer failed: '.$html);
}
$legacy='[{"image":"old.jpg"}]';$tv->set('value',$legacy);
$html=$tv->getRender(['inputTVid'=>$rootId],$legacy,$tv->getRenderDirectories('OnTVInputRenderList','input'),'input',null,'multipic');
if(strpos($html,'multipic-error')===false || strpos($html,'old.jpg')===false)throw new RuntimeException('Incompatible data was not preserved');
echo "PASS: installed MIGX renderer accepts empty sentinels and quoted JSON; incompatible contents preserved\n";

// Missing files must not disable the entire installed editor.
$oldResource=$modx->getObject(coreClass('modResource'),['pagetitle'=>'MultiPic upgrade preserved']);
$old=MultiPic\Gallery::decode($oldResource->getTVValue('multipicUpgradeGallery'));
$file=$service->file($old['items'][0]['file']);$backup=$file['path'].'.ci-backup';
rename($file['path'],$backup);
try {
 $tv->set('id',$rootId);
 $html=$tv->getRender(['inputTVid'=>$rootId],json_encode($old),$tv->getRenderDirectories('OnTVInputRenderList','input'),'input',null,'multipic');
 if(strpos($html,'data-multipic-config')===false || strpos($html,'_missing')===false || strpos($html,'multipic-error')!==false)throw new RuntimeException('Missing file blocked entire editor');
 echo "PASS: missing file rendered as removable card without disabling gallery\n";
}finally{rename($backup,$file['path']);}

$single=$modx->getObject(coreClass('modTemplateVar'),['name'=>'multipicCiSingle']) ?: $modx->newObject(coreClass('modTemplateVar'));
$single->fromArray(['name'=>'multipicCiSingle','type'=>'multipicsingle','input_properties'=>['folder'=>'single/ci/']]);
if (!$single->save()) throw new RuntimeException('Single TV creation failed');
$properties=$modx->runProcessor($propertiesAction,['type'=>'multipicsingle','tv'=>$single->get('id')])->getResponse();
if (is_array($properties)) $properties=json_encode($properties);
if (strpos($properties,'inopt_folder')===false || strpos($properties,'inopt_maxFiles')!==false) throw new RuntimeException('Single TV options incorrect');
checkSourceOptions((string)$properties,$single,$service);
require_once MODX_CORE_PATH.'components/multipic/model/SingleFile.php';
require_once MODX_CORE_PATH.'components/multipic/model/RemoteFile.php';
$config=$service->config($single,'web');
$files=new MultiPic\SingleFile($service,$config,$modx->getOption('table_prefix'));
$temp=tmpfile();
$path=stream_get_meta_data($temp)['uri'];
$sample=imagecreatetruecolor(3,2);
imagesetpixel($sample,0,0,random_int(1,0xffffff));
imagepng($sample,$path);
$result=$files->save($path,'Большая картинка тестовая фотография');
$url=$result['url'];
if (!preg_match('~/single/ci/bolshaya-kartinka-te-[a-f0-9]{5}\.png$~D',$url)) throw new RuntimeException('Unexpected URL '.$url);
if ($files->save($path,'copy.png')!==$result || $files->select('single/ci/'.basename($url))!==$result) throw new RuntimeException('Duplicate file');
if (!$modx->resource->setTVValue('multipicCiSingle',$url)) throw new RuntimeException('Single TV save failed');
$resource=$modx->getObject(coreClass('modResource'),$modx->resource->get('id'));
if ($resource->getTVValue('multipicCiSingle')!==$url) throw new RuntimeException('Plain URL expected');
$html=$single->renderInput($resource);
if (strpos($html,'data-single=')===false || strpos($html,$url)===false) throw new RuntimeException('Single TV render failed: '.$html);
$resource->setTVValue('multipicCiSingle','');
$service->cleanup();
if (!is_file($config['base'].'single/ci/'.basename($url))) throw new RuntimeException('Clearing a TV deleted the file');
foreach (['file:///etc/hosts','http://127.0.0.1/','http://example.org@localhost/','http://example.org:8080/'] as $bad) {
    try { MultiPic\RemoteFile::target($bad); } catch (RuntimeException $e) { continue; }
    throw new RuntimeException('Unsafe URL accepted');
}
echo "PASS: single TV options, transliteration, extensionless PNG, deduplication, direct URL and non-destructive clear\n";
