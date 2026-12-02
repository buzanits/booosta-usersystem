<?php
namespace booosta\usersystem;

require_once __DIR__ . '/../../../../vendor/autoload.php';

use booosta\Framework as b;
b::croot();
b::load();


class App extends Webappuser
{
  protected $name = 'user';
  #protected $usersystem_dir = '';
  public $base_dir = '/';
  #public $tpldir = 'vendor/booosta/usersystem/';
  public $subtpldir = 'vendor/booosta/usersystem/exec/';
  public $translator_dir = 'vendor/booosta/usersystem/exec';
  protected $translator_merge = true;
  protected $cfg_toptpl = 'blank.html';
  protected $urlhandler_action_paramlist = ['resetpasswordconfirm' => 'action/username/token', 'confirm' => 'action/username/token'];

  // Only these request fields are copied to the new user record. Without this whitelist a visitor could post
  // e.g. customer=<id>, active=1, token or logincookie. The password is set in before_add_() in encrypted form.
  protected $addvars = ['username', 'email'];

  // Registration throttle per client address: at most $register_max registrations within $register_window seconds
  protected $register_max = 5;
  protected $register_window = 3600;


  protected function action_default()
  {
    $this->maintpl = 'tpl/register.tpl';
    $this->extra_templates['LEFT'] = 'systpl/empty.tpl';
    if(!$this->config('allow_registration')) $this->raise_error($this->t('Registration not allowed'), '/user');

    $check = $this->makeInstance('Formchecker');
    $check->add_equal_field('password', 'password1');
    $check->add_regexp_field('username', '/^([A-Za-z0-9.@_-])+$/');
    $check->add_email_field('email');

    $check->set_errormessage('regexp_field', $this->t('username may only contain A-Z a-z 0-9 . @ _ -'));
    $check->set_errormessage('equal_field', $this->t('The passwords must match'));
    $check->set_errormessage('email_field', $this->t('The email address is incorrect'));

    $this->add_javascript($check);

    $ajax = $this->makeInstance('Ajax', 'username');
    $this->add_javascript($ajax, true);
    $this->TPL['ajaxurl'] = $this->kz_base_url() . $this->phpself . '?action=checkusername';

    $this->TPL['username_taken'] = $this->t('username already taken');
    $this->generate_form_token();
  }

  protected function action_checkusername()
  {
    $username = $this->VAR['username'] ?? null;

    // no lookups while registration is closed, and no arrays or oversized values
    if(!$this->config('allow_registration') || !is_string($username) || strlen($username) > 100):
      $this->no_output = true;
      return;
    endif;

    $found = $this->DB->query_value("select count(*) from user where username=?", $username);
    #$found = $this->authenicator->username_exists($this->VAR['username'], 'user');
    if($found) $result = 'duplicate'; else $result = 'ok';

    \booosta\ajax\Ajax::print_response('result', $result);
    $this->no_output = true;
  }

  // Lifetime of a password reset token in seconds
  protected $pwdtoken_lifetime = 3600;

  // Loads the user with the given username using a bound parameter. The username is never put into SQL text.
  protected function find_user($username)
  {
    if(!is_string($username) || $username === '' || strlen($username) > 100) return null;

    $id = (int)$this->DB->query_value('select id from `user` where username=?', $username);
    if($id <= 0) return null;

    $obj = $this->getDataobject('user', $id);   // numeric clause is resolved as primary key
    if(is_object($obj) && $obj->get('id')) return $obj;

    return null;
  }

  // Constant time comparison. A missing, empty or non-string token never matches.
  protected function token_valid($stored, $given)
  {
    if(!is_string($stored) || !is_string($given)) return false;
    if(strlen($stored) < 32 || strlen($given) < 32) return false;

    return hash_equals($stored, $given);
  }

  protected function new_token() { return bin2hex(random_bytes(32)); }

  protected function reset_token_valid($obj, $given)
  {
    $stored = $obj->get('usersettings', 'pwdtoken');
    if(!$this->token_valid($stored, $given)) return false;

    $time = (int)$obj->get('usersettings', 'pwdtoken_time');   // tokens without a timestamp are treated as expired
    return $time > 0 && time() - $time <= $this->pwdtoken_lifetime;
  }

  protected function kz_base_url()
  {
    $url = $this->config('url_kundenzone');
    if(is_string($url) && $url !== '') return rtrim($url, '/');

    return 'https://' . $_SERVER['SERVER_NAME'];
  }

  protected function validate_registration()
  {
    $username = $this->VAR['username'] ?? null;
    $password = $this->VAR['password'] ?? null;
    $password1 = $this->VAR['password1'] ?? null;
    $email = $this->VAR['email'] ?? null;

    // arrays (username[]=...) and missing values are rejected
    if(!is_string($username) || !is_string($password) || !is_string($password1) || !is_string($email))
      $this->raise_error($this->t('Invalid input'));

    // /D: without it "$" would also match before a trailing newline
    if(!preg_match('/^[A-Za-z0-9.@_-]{3,100}$/D', $username))
      $this->raise_error($this->t('username may only contain A-Z a-z 0-9 . @ _ -'));

    if($password !== $password1) $this->raise_error($this->t('The passwords must match'));
    if(strlen($password) < 8 || strlen($password) > 200) $this->raise_error($this->t('The password must have 8 to 200 characters'));

    if(strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false)
      $this->raise_error($this->t('The email address is incorrect'));

    if($this->DB->query_value('select count(*) from `user` where username=?', $username))
      $this->raise_error($this->t('username already taken'));
  }

  // Returns false if the client address has used up its registrations in the current window. Counting and recording
  // happen under one lock, so parallel requests cannot slip through. If the state file is unusable it fails closed.
  protected function register_throttle()
  {
    $file = sys_get_temp_dir() . '/kz_register_' . hash('sha256', $_SERVER['REMOTE_ADDR'] ?? '');
    $fh = @fopen($file, 'c+');
    if(!$fh) return false;

    $ok = false;
    if(flock($fh, LOCK_EX)):
      $now = time();
      $times = [];
      foreach(explode("\n", (string)stream_get_contents($fh)) as $t)
        if((int)$t > $now - $this->register_window) $times[] = (int)$t;

      if(count($times) < $this->register_max):
        $times[] = $now;
        $ok = true;
      endif;

      ftruncate($fh, 0);
      rewind($fh);
      fwrite($fh, implode("\n", $times));
      fflush($fh);
      flock($fh, LOCK_UN);
    endif;

    fclose($fh);
    return $ok;
  }

  protected function action_registerdo()
  {
    $this->extra_templates['LEFT'] = 'systpl/empty.tpl';
    if(!$this->config('allow_registration')) $this->raise_error($this->t('Registration not allowed'));

    // the checks in the form are JavaScript only, so they are repeated here before anything is written or mailed
    $this->validate_registration();

    if(!$this->register_throttle()) $this->raise_error($this->t('Too many registrations. Please try again later.'), '/user');

    $this->action_newdo();

    $this->goback = false;
    if($this->index) $this->backpage = $this->base_dir . $this->index; else $this->backpage = '/user_login';

    $this->TPL['output'] = $this->t('Register success');
  }

  protected function before_add_($data, $obj)
  {
    $password = $data['password'];

    $obj->set('password', $this->encrypt($password));
    $obj->set('active', 1);
    $obj->set('usersettings', ['email' => $data['email']]);

    if($this->config('ask_login_token') === true || $this->config('ask_login_token_user') === true):
      $obj->set('token', $this->generate_user_token());
    endif;

    if($this->config('confirm_registration')):
      $obj->set('active', 0);
      $token = $this->new_token();
      $obj->set('usersettings', ['email' => $data['email'], 'token' => $token]);

      /*
      $text = $this->t('You have been registered as') . " {$data['username']}.<br>\n<br>\n" . 
$this->t('Click on the following link to complete your registration') . ":<br>\n
<a href='http://{$_SERVER['SERVER_NAME']}$this->phpself?action=confirm&username={$data['username']}&token=$token'>
http://{$_SERVER['SERVER_NAME']}$this->phpself?action=confirm&username={$data['username']}&token=$token</a><br>\n<br>\n";
      */

      $u_html = htmlspecialchars($data['username'], ENT_QUOTES, 'UTF-8');
      $link = $this->kz_base_url() . '/user_register/confirm/' . rawurlencode($data['username']) . '/' . $token;
      $link_html = htmlspecialchars($link, ENT_QUOTES, 'UTF-8');

      $text = $this->t('You have been registered as') . " $u_html.<br>\n<br>\n" .
$this->t('Click on the following link to complete your registration') . ":<br>\n
<a href='$link_html'>$link_html</a><br>\n<br>\n";

      $mailer = $this->makeInstance('Email', $this->config('mail_sender'), $data['email'], $this->t('Your registration with Booosta'), $text);
      if($this->config('mail_backend') == 'smtp'):
        $mailer->set_smtp_params($this->config('mail_smtp_params'));
        $mailer->set_backend('smtp');
      endif;

      $mailer->send();
    endif;
  }

  protected function after_add_($data, $newid)
  {
    $ur = $this->makeDataobject('user_role');
    $ur->set('user', $newid);
    $ur->set('role', $this->DB->query_value("select id from role where name='Customer'"));
    $ur->insert();
  }

  protected function action_confirm()
  {
    $obj = $this->find_user($this->VAR['username'] ?? null);
    if($obj):
      $token = $obj->get('usersettings', 'token');

      if($this->token_valid($token, $this->VAR['token'] ?? null)):
        $obj->set('active', 1);
        $obj->del('usersettings', 'token');
        $obj->update();

        $message = $this->t('Your account has been successully confirmed. You can now login with your username and password.');
      else:
        $message = $this->t('Wrong token or username.');
      endif;
    else:
      // same message as for a wrong token, and no request data in the output
      $message = $this->t('Wrong token or username.');
    endif;

    $this->maintpl = \booosta\webapp\FEEDBACK;
    $this->goback = false;
    if($this->index) $this->backpage = $this->base_dir . $this->index; else $this->backpage = '/user';
    $this->TPL['output'] = $message;
    $this->extra_templates['LEFT'] = \booosta\webapp\FEEDBACK;
  }
      
  protected function action_resetpassword()
  {
    $this->extra_templates['LEFT'] = 'systpl/empty.tpl';
    $this->maintpl = 'tpl/resetpassword.tpl';
  }

  protected function action_resetpassworddo()
  {
    $this->extra_templates['LEFT'] = 'systpl/empty.tpl';

    $obj = $this->find_user($this->VAR['username'] ?? null);
    $email = $obj ? $this->DB->query_value('select email from customer where id=?', $obj->get('customer')) : null;

    if(!$obj || filter_var($email, FILTER_VALIDATE_EMAIL) === false)
      $this->raise_error($this->t('username or Email not found'), 'user_register/resetpassword');

    $token = $this->new_token();
    $obj->set('usersettings', 'pwdtoken', $token);
    $obj->set('usersettings', 'pwdtoken_time', time());
    $obj->update();

    /*
    $text = $this->t('Your password can be reset using this link') . ":<br>\n
<a href='http://{$_SERVER['SERVER_NAME']}$this->phpself?action=resetpasswordconfirm&username={$this->VAR['username']}&token=$token'>
http://{$_SERVER['SERVER_NAME']}$this->phpself?action=resetpasswordconfirm&username={$this->VAR['username']}&token=$token</a><br>\n<br>\n";
    */

    $link = $this->kz_base_url() . '/user_register/resetpasswordconfirm/' . rawurlencode($this->VAR['username']) . '/' . $token;
    $link_html = htmlspecialchars($link, ENT_QUOTES, 'UTF-8');

    $text = $this->t('Your password can be reset using this link') . ":<br>\n
<a href='$link_html'>$link_html</a><br>\n<br>\n";

    $mailer = $this->makeInstance('Email', $this->config('mail_sender'), $email, $this->t('Booosta password reset'), $text);
    if($this->config('mail_backend') == 'smtp'):
      $mailer->set_smtp_params($this->config('mail_smtp_params'));
      $mailer->set_backend('smtp');
    endif;

    $mailer->send();

    $this->maintpl = \booosta\webapp\FEEDBACK;
    $this->TPL['output'] = $this->t('You will receive an email with a link to the password reset page');
    $this->goback = false;
    $this->backpage = '/user';
  }

  protected function action_resetpasswordconfirm()
  {
    $this->extra_templates['LEFT'] = 'systpl/empty.tpl';

    $obj = $this->find_user($this->VAR['username'] ?? null);
    if($obj):
      if($this->reset_token_valid($obj, $this->VAR['token'] ?? null)):
        $this->maintpl = 'tpl/setpassword.tpl';

        // only validated values reach the template, and they are escaped for the hidden fields
        $this->TPL['username'] = htmlspecialchars($this->VAR['username'], ENT_QUOTES, 'UTF-8');
        $this->TPL['token'] = htmlspecialchars($this->VAR['token'], ENT_QUOTES, 'UTF-8');

        $check = $this->makeInstance('Formchecker');
        $check->add_equal_field('password', 'password1');
        $check->set_errormessage('equal_field', $this->t('The passwords must match'));
        $this->add_javascript($check, true);  // last param: add <script> tags

        return;
      endif;
    endif;

    #$this->raise_error($this->t('Wrong token or username.'), $this->usersystem_dir . 'vendor/booosta/usersystem/exec/user.php');
    $this->raise_error($this->t('Wrong token or username.'), '/user');
  }

  protected function action_setpassword()
  {
    $this->extra_templates['LEFT'] = 'systpl/empty.tpl';
    $this->maintpl = \booosta\webapp\FEEDBACK;

    $obj = $this->find_user($this->VAR['username'] ?? null);
    if($obj):
      if($this->reset_token_valid($obj, $this->VAR['token'] ?? null)):
        $password = $this->VAR['password'] ?? null;

        // the equality check in the form is JavaScript only, so it is repeated here
        if(!is_string($password) || $password === '' || $password !== ($this->VAR['password1'] ?? null))
          $this->raise_error($this->t('The passwords must match'), '/user');

        $obj->set('password', $this->encrypt($password));
        $obj->del('usersettings', 'pwdtoken');
        $obj->del('usersettings', 'pwdtoken_time');

        $obj->update();

        $this->TPL['output'] = $this->t('Your password has been reset. You can now login in with the new password');
        $this->goback = false;
        $this->backpage = '/user';
        return;
      endif;
    endif;

    $this->raise_error($this->t('Wrong token or username.'), '/user');
  }
}

$app = new App();
$app();

