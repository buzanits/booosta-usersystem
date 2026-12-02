<?php
namespace booosta\usersystem;

require_once __DIR__ . '/../../../../vendor/autoload.php';

use booosta\Framework as b;
b::croot();
b::load();


class App extends Webappadmin
{
  #protected $usersystem_dir = '';
  public $base_dir = '/';
  public $tpldir = 'vendor/booosta/usersystem/';
  public $translator_dir = 'vendor/booosta/usersystem';
  public $translator_merge = true;

  protected function safe_backpage($bp)
  {
    if(!is_string($bp) || $bp === '' || strlen($bp) > 255) return null;
    if(!preg_match('#^[A-Za-z0-9_][A-Za-z0-9_./?=&%-]*$#', $bp)) return null;
    if(strpos($bp, '//') !== false || strpos($bp, '..') !== false) return null;
    return $bp;
  }

  protected function action_default()
  {
    if(method_exists($this, 'before_login')) $this->before_login();
    if(method_exists($this, 'before_login_admin')) $this->before_login_admin();

    $param = [];
    $ask_login_token = $this->config('ask_login_token') ?? $this->config('ask_login_token_admin');
    if($ask_login_token) $param['login_param_1'] = $this->VAR['token'];

    if($this->VAR['rememberme']) $param['store_logincookie'] = true;

    $password = $this->VAR['password'];
    unset($this->VAR['password']);  // remove password from memory after usage
    $user = $this->makeInstance("\\booosta\\usersystem\\adminuser", $this->VAR['username'], $password, $param);

    $safe_backpage = $this->safe_backpage($this->VAR['backpage']);
    if($safe_backpage) $this->backpage = $this->base_dir . $safe_backpage;
    elseif($this->index) $this->backpage = $this->index;
    #elseif($this->index) $this->backpage = $this->base_dir . $this->index;
    else $this->backpage = 'vendor/booosta/usersystem/adminuser.php';

    $this->TPL['AUTH_USER'] = $user->get_username();
    $this->user_id = $user->get_id();
    $this->maintpl = \booosta\webapp\FEEDBACK;

    if(!is_object($user) || !$user->is_valid()) $this->auth_user();

    if(method_exists($this, 'after_login')) $this->after_login();
    if(method_exists($this, 'after_login_admin')) $this->after_login_admin();
  }
}

$app = new App();
$app();
