<?= "<?php\n"; ?>

declare(strict_types=1);

namespace <?= $namespace; ?>;

use App\Model\<?= $model; ?>\Event;
use Prooph\Bundle\EventStore\Projection\ReadModelProjection;
use Prooph\EventStore\Projection\ReadModelProjector;

/**
 * @method \Prooph\EventStore\Projection\ReadModel readModel()
 */
class <?= $class_name; ?> implements ReadModelProjection
{
    #[\Override]
    public function project(ReadModelProjector $projector): ReadModelProjector
    {
        $projector->fromStream('<?= $stream_name; ?>')
            ->when([
                Event\<?= $model; ?>WasAdded::class => function (
                    array $state,
                    Event\<?= $model; ?>WasAdded $event,
                ): void {
                    /** @var <?= $read_model_class_short; ?> $readModel */
                    /** @var ReadModelProjector $this */
                    $readModel = $this->readModel();
                    $readModel->stack(
                        'insert',
                        [
                            '<?= $id_field; ?>' => $event->aggregateId(),
                            '<?= $name_field; ?>' => $event-><?= $name_property; ?>()->toString(),
                        ],
                    );
                },

                Event\<?= $model; ?>WasChanged::class => function (
                    array $state,
                    Event\<?= $model; ?>WasChanged $event,
                ): void {
                    /** @var <?= $read_model_class_short; ?> $readModel */
                    /** @var ReadModelProjector $this */
                    $readModel = $this->readModel();
                    $readModel->stack(
                        'update',
                        $event->aggregateId(),
                        [
                            '<?= $name_field; ?>' => $event->new<?= $name_class_short; ?>()->toString(),
                        ],
                    );
                },

                Event\<?= $model; ?>WasDeleted::class => function (
                    array $state,
                    Event\<?= $model; ?>WasDeleted $event,
                ): void {
                    /** @var <?= $read_model_class_short; ?> $readModel */
                    /** @var ReadModelProjector $this */
                    $readModel = $this->readModel();
                    $readModel->stack('remove', $event->aggregateId());
                },
            ]);

        return $projector;
    }
}
