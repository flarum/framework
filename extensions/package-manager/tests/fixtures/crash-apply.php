<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

/*
 * Runs one apply and SIGKILLs itself at a named step.
 *
 * A real SIGKILL, not a thrown exception. An exception unwinds the stack and
 * runs destructors and finally blocks; a host killing a request does not. The
 * whole claim being tested is "an interrupted apply is recoverable", and it is
 * only worth anything if the interruption is the real thing.
 *
 * argv: <vendorDir> <stagingDir> <trashDir> <journalPath> <changesJson> <killAt> [killOnPackage]
 * killAt is a step label — journalled | stashed | installed | completed — or
 * "never" to run to completion.
 */
require is_file(__DIR__.'/../../vendor/autoload.php') ? __DIR__.'/../../vendor/autoload.php' : __DIR__.'/../../../../vendor/autoload.php';

use Flarum\ExtensionManager\Apply\Applier;
use Flarum\ExtensionManager\Apply\Journal;
use Flarum\ExtensionManager\Plan\Change;
use Flarum\ExtensionManager\Testing\EnglishTranslator;

[$script, $vendor, $staging, $trash, $journalPath, $changesJson, $killAt] = $argv;
$killOnPackage = $argv[7] ?? '';
// "steps": one applyOne() per change, as the step driver calls it, which is
// also how a resumed run reaches the applier again.
$mode = $argv[8] ?? 'apply';

$changes = array_map(
    fn (array $row): Change => Change::fromArray($row),
    json_decode($changesJson, true, 512, JSON_THROW_ON_ERROR)
);

$journal = new Journal(EnglishTranslator::make(), $journalPath);

$applier = new Applier(EnglishTranslator::make(), $vendor, $staging, $trash, $journal, function (string $label, Change $change) use ($killAt, $killOnPackage): void {
    if ($label === $killAt && ($killOnPackage === '' || $change->package === $killOnPackage)) {
        // No shutdown functions, no flush, no unwinding — exactly what a host
        // killing an overrunning request does.
        posix_kill(posix_getpid(), SIGKILL);
        usleep(500000);   // unreachable in practice; guards against a missed signal
    }
});

if ($mode === 'steps') {
    foreach ($changes as $change) {
        $applier->applyOne($change);
    }
} else {
    $applier->apply($changes);
}

echo "completed\n";
