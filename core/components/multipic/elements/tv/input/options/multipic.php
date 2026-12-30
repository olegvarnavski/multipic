<?php
$modx->smarty->assign('multipic_single',false);
return $modx->smarty->fetch($modx->getOption('core_path').'components/multipic/elements/tv/input/tpl/options.tpl');
