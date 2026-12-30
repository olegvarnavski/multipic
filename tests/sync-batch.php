<?php
// Isolated MODX 3 adapter. SQLite simulates the advisory lock only for this single writer.
namespace MODX\Revolution;
require __DIR__.'/../core/components/multipic/model/Service.php';
define('MODX_CORE_PATH',__DIR__.'/');
final class modX {
    public $sql = 0;
    public $db;
    public function __construct() {
        $this->db=new \PDO('sqlite::memory:');
        $this->db->setAttribute(\PDO::ATTR_ERRMODE,\PDO::ERRMODE_EXCEPTION);
        $this->db->sqliteCreateFunction('GET_LOCK',function(){return 1;});
        $this->db->sqliteCreateFunction('RELEASE_LOCK',function(){return 1;});
        $this->db->exec('CREATE TABLE tv(contentid INT,tmplvarid INT,value TEXT);
            CREATE TABLE t_multipic_files(id TEXT PRIMARY KEY);
            CREATE TABLE t_multipic_refs(resource INT,tv INT,file TEXT,PRIMARY KEY(resource,tv,file));');
    }
    public function getOption($name){return 't_';}
    public function getTableName($class){return 'tv';}
    public function prepare($sql){$this->sql++;return $this->db->prepare($sql);}
    public function beginTransaction(){return $this->db->beginTransaction();}
    public function commit(){return $this->db->commit();}
    public function rollBack(){return $this->db->rollBack();}
}
$m=new modX();
$s=new \MultiPic\Service($m);
$db=$m->db;
$items=[];
foreach ([10,50,200,401] as $n) {
    for ($i=count($items);$i<$n;$i++) {
        $id=sprintf('%032x',$i);
        $db->prepare('INSERT INTO t_multipic_files VALUES (?)')->execute([$id]);
        $items[]=['file'=>$id];
    }
    $db->exec('DELETE FROM tv');
    $db->prepare('INSERT INTO tv VALUES(1,2,?)')->execute([json_encode(['type'=>'multipic','version'=>1,'items'=>$items])]);
    $m->sql=0;
    $s->syncResource(1);
    if ($m->sql!==4+2*(int)ceil($n/200)) throw new \RuntimeException('Unexpected statement count');
    echo "$n images: $m->sql statements\n";
    if ($db->query('SELECT COUNT(*) FROM t_multipic_refs')->fetchColumn()!=$n) throw new \RuntimeException('Reference count');
}
$db->exec('DELETE FROM t_multipic_files');
try {
    $s->syncResource(1);
    throw new \LogicException('Missing file accepted');
} catch (\RuntimeException $error) {
    if (strpos($error->getMessage(),'неизвестный файл')===false) throw $error;
}
if ($db->query('SELECT COUNT(*) FROM t_multipic_refs')->fetchColumn()!=401) throw new \RuntimeException('References lost');
