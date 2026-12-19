<?php

declare(strict_types=1);

namespace Fledge\Fiber\Search;

use Illuminate\Container\Container;
use PDPhilip\Elasticsearch\Connection;
use PDPhilip\Elasticsearch\ElasticClient;

/**
 * PDPhilip Elasticsearch connection that transports through Fledge's fiber-aware
 * HTTP client (see ElasticClientFactory) instead of Guzzle's default curl handler.
 *
 * @deprecated Since v13.48.0.1, to be removed in a later release. Use the `elasticsearch` database driver of webpatser/fledge-elasticsearch (`Fledge\Elasticsearch\Laravel\Connection`), which replaces pdphilip/elasticsearch.
 */
final class FledgeElasticConnection extends Connection
{
    #[\Override]
    protected function createConnection(): ElasticClient
    {
        $builder = Container::getInstance()->make(ElasticClientFactory::class)->builder($this->config);

        $builder = $this->builderOptions($builder);

        return new ElasticClient($builder->build());
    }
}
