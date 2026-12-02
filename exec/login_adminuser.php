<?php
namespace booosta\usersystem;

require_once __DIR__ . '/../../../../vendor/autoload.php';

use booosta\Framework as b;
b::croot();
b::load();


class App extends Webappadmin
{
  public $base_dir = '/';
  #public $base_dir = '../../../../';
  public $usersystem_dir = '/vendor/booosta/usersystem/exec/';
  public $tpldir = '/vendor/booosta/usersystem/exec/tpl/';
  public $translator_dir = '/vendor/booosta/usersystem';
  public $translator_merge = true;

  // Accept only a local relative path as backpage (prevents open redirects). Returns null if unsafe.
  protected function safe_backpage($bp)
  {
    if(!is_string($bp) || $bp === '' || strlen($bp) > 255) return null;
    if(!preg_match('#^[A-Za-z0-9_][A-Za-z0-9_./?=&%-]*$#', $bp)) return null;
    if(strpos($bp, '//') !== false || strpos($bp, '..') !== false) return null;
    return $bp;
  }

  protected function init()
  {
    parent::init();

    // first try cookie login
    $user = $this->makeInstance("\\booosta\\usersystem\\adminuser");

    if(is_object($user) && $user->is_valid()):
      $safe_backpage = $this->safe_backpage($this->VAR['backpage']);
      if($safe_backpage) $this->backpage = $this->base_dir . $safe_backpage;
      elseif($this->index) $this->backpage = $this->index;
      else $this->backpage = 'vendor/booosta/usersystem/exec/adminuser.php';

      if($this->index) $this->backpage = $this->index; else $this->backpage = 'vendor/booosta/usersystem/admin.php';
      $this->TPL['AUTH_USER'] = $user->get_username();
      $this->maintpl = 'systpl/feedback.tpl';

      if(method_exists($this, 'after_login')) $this->after_login();
      if(method_exists($this, 'after_login_admin')) $this->after_login_admin();;
    else:   // cookie login failed - show username + password form
      $template_module = $this->config('template_module');
      $cfg_toptpl = $this->config('login_toptpl');

      if($template_module && $cfg_toptpl) $this->toptpl = "$this->base_dir/vendor/booosta/$template_module/$cfg_toptpl";
      elseif($template_module) $this->toptpl = "{$this->base_dir}vendor/booosta/$template_module/src/login.html";
      elseif($template_module) $this->toptpl = "$this->base_dir/vendor/booosta/$template_module/src/blank.html";
      elseif($cfg_toptpl) $this->toptpl = $this->base_dir . $cfg_toptpl;
      else $this->toptpl = $this->base_dir . 'vendor/booosta/bootstrap/src/blank.html';
      #\booosta\debug("toptpl: $this->toptpl");

      $this->extra_templates = ['MAIN' => $this->usersystem_dir . "tpl/adminuser_login.tpl"];

      if($_SESSION['login_failure']) $this->TPL['login_message'] = $this->t('Wrong username or password');
      else $this->TPL['login_message'] = $this->t('You are not logged in or your session has expired');

      unset($_SESSION['login_failure']);
    
      if($this->config('ask_login_token') === true || $this->config('ask_login_token_admin') === true) $this->TPL['login_token'] = true;
      elseif($this->config('ask_login_token') == 'optional' || $this->config('ask_login_token_admin') == 'optional') $this->TPL['login_token_optional'] = true;;
    endif;
  }
}

$app = new App();
$app();
