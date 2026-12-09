<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once AKH_ROOT . '/includes/auth.php';
require_once AKH_ROOT . '/includes/csrf.php';
require_once AKH_ROOT . '/includes/whatsapp-tasks.php';

$pageTitle = 'Client login — ' . SITE_NAME;
$metaDescription = 'Customer portal for ' . SITE_NAME . '.';
$bodyClass = 'page-portal';

$error = '';
$dbError = '';

try {
    akh_customer_accounts();
} catch (Throwable $e) {
    $dbError = 'Could not connect to the database. Start MySQL and check config/database.local.php. Detail: ' . trim((string) $e->getMessage());
}

if (akh_customer_current() !== null) {
    header('Location: ' . base_path('customer/dashboard.php'));
    exit;
}

$activeTab = trim((string) ($_GET['mode'] ?? 'task')) === 'password' ? 'password' : 'task';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!akh_csrf_verify($_POST['csrf_token'] ?? null)) {
        $error = 'Security check failed. Refresh the page and try again.';
    } else {
        $loginAction = trim((string) ($_POST['login_action'] ?? 'task_login'));

        if ($loginAction === 'task_login') {
            $activeTab = 'task';
            $phone = trim((string) ($_POST['phone'] ?? ''));
            $taskCode = trim((string) ($_POST['task_code'] ?? ''));

            $tries = (array) ($_SESSION['akh_client_task_login_attempts'] ?? []);
            $now = time();
            $tries = array_values(array_filter($tries, static fn ($t): bool => is_int($t) && $t > ($now - 900)));

            if ($dbError !== '') {
                // Shown via $dbError banner only.
            } elseif (count($tries) >= 10) {
                $error = 'Too many sign-in attempts. Please wait a few minutes and try again.';
            } elseif ($phone === '' || $taskCode === '') {
                $error = 'Enter both your registered WhatsApp number and a task ID (e.g. AS0208).';
            } else {
                $matched = akh_wa_verify_client_phone_and_task_code($phone, $taskCode);
                if ($matched !== null) {
                    unset($_SESSION['akh_client_task_login_attempts']);
                    akh_customer_login_by_phone(
                        (string) ($matched['phone'] ?? $phone),
                        (string) ($matched['customer_name'] ?? ''),
                        isset($matched['customer_id']) ? (int) $matched['customer_id'] : null
                    );
                    header('Location: ' . base_path('customer/dashboard.php'));
                    exit;
                }
                $tries[] = $now;
                $_SESSION['akh_client_task_login_attempts'] = $tries;
                $error = 'We could not match that phone number and task ID. Check both and try again.';
            }
        } else {
            $activeTab = 'password';
            $user = trim((string) ($_POST['username'] ?? ''));
            $pass = (string) ($_POST['password'] ?? '');

            if ($dbError !== '') {
                // Shown via $dbError banner only.
            } elseif ($user === '' || $pass === '') {
                $error = 'Enter username and password.';
            } else {
                try {
                    if (akh_customer_accounts() === [] && !AKH_DEV_TEST_LOGIN) {
                        $error = 'No customer accounts are configured.';
                    } elseif (!akh_customer_login($user, $pass)) {
                        $error = 'Invalid username or password.';
                    } else {
                        header('Location: ' . base_path('customer/dashboard.php'));
                        exit;
                    }
                } catch (Throwable $e) {
                    $error = 'Sign-in failed (database error). Check MySQL and config/database.local.php.';
                }
            }
        }
    }
}

$pageCsrf = akh_csrf_token();

require_once AKH_ROOT . '/includes/header.php';
?>

  <main id="main" class="portal-main">
    <div class="portal-card">
      <h1 class="portal-title">Client login</h1>
      <p class="portal-lead">Sign in with your WhatsApp-registered number and any task ID (e.g. <strong>AS0208</strong>) to view your projects, status, preview links, and final deliverables.</p>

      <?php if ($dbError !== ''): ?>
        <p class="banner banner--err" role="alert"><?php echo h($dbError); ?></p>
      <?php endif; ?>
      <?php if ($error !== '' && $dbError === ''): ?>
        <p class="banner banner--err" role="alert"><?php echo h($error); ?></p>
      <?php endif; ?>

      <div style="display:flex;gap:0.5rem;margin-bottom:1.1rem;" role="tablist" aria-label="Sign in method">
        <button type="button" class="btn btn--sm <?php echo $activeTab === 'task' ? 'btn--primary' : 'btn--ghost'; ?>" data-login-tab="task" aria-selected="<?php echo $activeTab === 'task' ? 'true' : 'false'; ?>">Phone &amp; Task ID</button>
        <button type="button" class="btn btn--sm <?php echo $activeTab === 'password' ? 'btn--primary' : 'btn--ghost'; ?>" data-login-tab="password" aria-selected="<?php echo $activeTab === 'password' ? 'true' : 'false'; ?>">Username &amp; password</button>
      </div>

      <div id="login-panel-task"<?php echo $activeTab === 'task' ? '' : ' hidden'; ?>>
        <form class="portal-form" method="post" action="">
          <input type="hidden" name="csrf_token" value="<?php echo h($pageCsrf); ?>" />
          <input type="hidden" name="login_action" value="task_login" />
          <label class="field">
            <span>Registered WhatsApp number</span>
            <input type="tel" name="phone" required autocomplete="tel" maxlength="20" placeholder="+91 98765 43210" value="<?php echo h((string) ($_POST['phone'] ?? '')); ?>" />
          </label>
          <label class="field">
            <span>Any task ID from your WhatsApp updates</span>
            <input type="text" name="task_code" required maxlength="32" placeholder="e.g. AS0208" value="<?php echo h((string) ($_POST['task_code'] ?? '')); ?>" />
          </label>
          <button type="submit" class="btn btn--primary btn--block">View my projects</button>
        </form>
      </div>

      <div id="login-panel-password"<?php echo $activeTab === 'password' ? '' : ' hidden'; ?>>
        <form class="portal-form" method="post" action="" autocomplete="username">
          <input type="hidden" name="csrf_token" value="<?php echo h($pageCsrf); ?>" />
          <input type="hidden" name="login_action" value="password" />
          <label class="field">
            <span>Username</span>
            <input type="text" name="username" required autocomplete="username" maxlength="120" />
          </label>
          <label class="field">
            <span>Password</span>
            <input type="password" name="password" required autocomplete="current-password" maxlength="500" />
          </label>
          <button type="submit" class="btn btn--primary btn--block">Sign in</button>
        </form>
      </div>

      <script>
        (function () {
          var btns = document.querySelectorAll('[data-login-tab]');
          var taskPanel = document.getElementById('login-panel-task');
          var passPanel = document.getElementById('login-panel-password');
          btns.forEach(function (btn) {
            btn.addEventListener('click', function () {
              var mode = btn.getAttribute('data-login-tab');
              var isTask = mode === 'task';
              if (taskPanel) taskPanel.hidden = !isTask;
              if (passPanel) passPanel.hidden = isTask;
              btns.forEach(function (b) {
                var active = b.getAttribute('data-login-tab') === mode;
                b.classList.toggle('btn--primary', active);
                b.classList.toggle('btn--ghost', !active);
                b.setAttribute('aria-selected', active ? 'true' : 'false');
              });
            });
          });
        })();
      </script>

      <p class="portal-foot">
        <?php if (AKH_ALLOW_CLIENT_REGISTRATION): ?>
          <a class="text-link" href="<?php echo h(base_path('customer/register.php')); ?>">Create an account</a>
          ·
        <?php endif; ?>
        <a class="text-link" href="<?php echo h(base_path('index.php')); ?>">← Back to website</a>
      </p>
    </div>
  </main>

<?php require_once AKH_ROOT . '/includes/footer.php'; ?>
