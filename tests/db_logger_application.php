<?php

declare(strict_types=1);

/**
 * Load the real Config class from a disposable Composer-style installation.
 * A symlink to the source file would make PHP's __DIR__ point to the checkout.
 *
 * @param string $root Empty test application directory owned by the caller.
 * @return void
 * @throws RuntimeException When the installed directory or copy cannot be created.
 */
function installDbLoggerConfig(string $root): void
{
    $classes=$root.'/vendor/rizwanjiwan/commonpub/src/classes';
    if(!mkdir($classes, 0700, true) || !copy(dirname(__DIR__).'/src/classes/Config.php', $classes.'/Config.php'))
        throw new RuntimeException('Unable to install the test configuration class.');
    require $classes.'/Config.php';
}

/**
 * Remove only the Config copy and empty directories created for this test.
 *
 * @param string $root Temporary application directory passed to installDbLoggerConfig().
 * @return void
 * @throws ErrorException|Error When the test warning handler reports a filesystem failure.
 */
function removeDbLoggerConfig(string $root): void
{
    $directory=$root.'/vendor/rizwanjiwan/commonpub/src/classes';
    unlink($directory.'/Config.php');
    for($level=0; $level<5; $level++)
    {
        rmdir($directory);
        $directory=dirname($directory);
    }
}
