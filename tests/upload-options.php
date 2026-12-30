<?php
require_once __DIR__.'/../core/components/multipic/model/Service.php';
use MultiPic\Service;
class TestFileMediaSource {
    function initialize() {}
    function getPropertyList(){return [];}
    function getBasePath(){return __DIR__;}
    function getBaseUrl(){return '/';}
    function get($key){return 1;}
    function checkPolicy($permission){return true;}
    function getOption($key){return 'png,jpg';}
}
$service=new Service(new class {
    function getOption($key,$options=null,$fallback=null){
        return ['upload_maxsize'=>1234567,'upload_files'=>'png,pdf,jpg'][$key]??$fallback;
    }
});
$tv=new class {
    public $extra=[];
    function getSource($context){return new TestFileMediaSource;}
    function get($key){return ['name'=>'photo','type'=>'multipic','input_properties'=>$this->extra+[
        'folder'=>'pics/{context}/{tv}/{id}/','filename'=>'house-{parent}-{name}','extensions'=>'png,pdf'
    ]][$key];}
};
$res=new class { function get($key){return $key==='id'?17:2;} };
$cfg=$service->config($tv,'web',$res);
if ($cfg['folder']!=='pics/web/photo/' || $cfg['max_bytes']!==1234567 ||
    Service::stem('front.png','',$cfg)!=='house-2-front' ||
    MultiPic\SingleFile::extensions($cfg)!==['png']) throw new Exception('Unexpected upload options');
$file=tempnam(sys_get_temp_dir(),'mp-test');
try {
    imagepng(imagecreatetruecolor(2400,1200),$file);
    $out=$service->readScaled($file,'png',$cfg);
    if(imagesx($out)!==2000 || imagesy($out)!==1000)throw new Exception('Unexpected size');
} finally { unlink($file); }
if ($cfg['autoFolder'] || $cfg['allowJs'] || $cfg['allowCss']) throw new Exception('Unexpected default');
$tv->extra=['autoFolder'=>1,'allowJs'=>'1','allowCss'=>'1'];
$gallery=$service->config($tv,'web',$res);
if ($gallery['folder']!=='pics/web/photo/img/' || $gallery['allowCss'] || $gallery['allowJs']) throw new Exception('Gallery settings');
foreach (['JPEG'=>'img','mov'=>'video','pdf'=>'docs','xls'=>'docs','svg'=>'svg','scss'=>'css','js'=>'js','wav'=>'audio','zip'=>'archives'] as $ext=>$group) {
    if (MultiPic\SingleFile::group($ext)!==$group) throw new Exception($ext);
}
define('MODX_CORE_PATH',__DIR__);
$storage=new Service(new class {
    function getOption($key){return '';}
    function prepare($sql){return $this;}
    function execute($args){return true;}
    function fetchColumn(){return 1;}
});
$base=sys_get_temp_dir().'/mp-'.bin2hex(random_bytes(6)).'/';
mkdir($base);
$settings=array_merge($cfg,['base'=>$base,'folder'=>'pics/','base_url'=>'/','upload_types'=>'','tv_types'=>'','allowed_types'=>'']);
$svg='<svg xmlns="http://www.w3.org/2000/svg"><path d="M0 0"/></svg>';
$check=function($name,$data,$options,$expected) use($storage,$base,$settings){
    file_put_contents($base.$name,$data);
    try {
        $single=new MultiPic\SingleFile($storage,$options+$settings,'');
        $url=$single->save($base.$name,$name)['url'];
        unlink($base.ltrim($url,'/'));
        if (!$expected || dirname($url)!==$expected) throw new Exception('Unexpected path '.$url);
    } catch (RuntimeException $e) {
        if ($expected) throw $e;
    } finally {unlink($base.$name);}
};
$check('logo.svg',$svg,['relativePath'=>true],'pics');
$check('logo.svg',$svg,[],'/pics');
$check('logo.svg',$svg,['autoFolder'=>true],'/pics/svg');
$check('logo.svg',$svg,['allowed_types'=>'png'],false);
foreach (['<script/>','<g onload="x"/>','<use href="https://example.org"/>'] as $bad)
    $check('logo.svg',str_replace('</svg>',$bad.'</svg>',$svg),[],false);
foreach (['js'=>'const x = 1;', 'css'=>'body { color: red; }','scss'=>'$x: red;'] as $ext=>$code) {
    $flags=['autoFolder'=>true,($ext==='js'?'allowJs':'allowCss')=>true];
    $check('test.'.$ext,$code,[],false);
    $check('test.'.$ext,$code,$flags+['upload_types'=>'jpg'],false);
    $check('test.'.$ext,$code,$flags,$ext==='js'?'/pics/js':'/pics/css');
}
foreach (['pics/js','pics/css','pics/svg','pics',''] as $dir) rmdir($base.$dir);
echo "upload options ok\n";
