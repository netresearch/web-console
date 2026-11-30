<?php

declare(strict_types=1);

/**
 * Rendered by \Netresearch\WebConsole\WebConsole::renderPage() once the
 * console is configured. Loads the terminal shell. Locals:
 *
 * @var string      $head               shared <head> fragment (favicon, viewport, title)
 * @var string      $css                pre-bundled CSS (normalize + terminal + project styles)
 * @var string      $js                 pre-bundled JS  (jquery + mousewheel + terminal + app)
 * @var string|null $initialEnvironment script-safe JSON when the login is switched off, null otherwise
 */
?><!DOCTYPE html>
<html class="no-js">
    <head>
        <?php echo $head; ?>
        <style type="text/css"><?php echo $css; ?></style>
        <?php if ($initialEnvironment !== null) { ?>
        <script type="text/javascript">var __NO_LOGIN__ = true; var __INITIAL_ENVIRONMENT__ = <?php echo $initialEnvironment; ?>;</script>
        <?php } ?>
        <script type="text/javascript"><?php echo $js; ?></script>
    </head>
    <body></body>
</html>
