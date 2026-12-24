<?= "<?php\n"; ?>

declare(strict_types=1);

namespace <?= $namespace; ?>;

use <?= $id_class; ?>;

interface <?= $class_name; ?><?= "\n"; ?>
{
    #[\NoDiscard('it returns false when it can\'t be deleted, instead of throwing')]
    public function __invoke(<?= $id_class_short; ?> $<?= $id_property; ?>): bool;
}
