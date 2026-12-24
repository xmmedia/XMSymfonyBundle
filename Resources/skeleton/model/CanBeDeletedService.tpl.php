<?= "<?php\n"; ?>

declare(strict_types=1);

namespace <?= $namespace; ?>;

use <?= $id_class; ?>;

final readonly class <?= $class_name; ?> implements \<?= $can_be_deleted_interface_class; ?><?= "\n"; ?>
{
    #[\Override]
    #[\NoDiscard('it returns false when it can\'t be deleted, instead of throwing')]
    public function __invoke(<?= $id_class_short; ?> $<?= $id_property; ?>): bool
    {
        return true;
    }
}
