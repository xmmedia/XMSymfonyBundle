<?php

declare(strict_types=1);

namespace Xm\SymfonyBundle\EventStore;

use Prooph\Common\Messaging\Message;
use Prooph\EventStore\Metadata\MetadataEnricher;
use Xm\SymfonyBundle\DataProvider\IssuerProvider;

class MetadataIssuedByEnricher implements MetadataEnricher
{
    public function __construct(private readonly IssuerProvider $issuerProvider)
    {
    }

    #[\Override]
    #[\NoDiscard('it returns a new message')]
    public function enrich(Message $message): Message
    {
        return $message->withAddedMetadata(
            'issuedBy',
            $this->issuerProvider->getIssuer(),
        );
    }
}
