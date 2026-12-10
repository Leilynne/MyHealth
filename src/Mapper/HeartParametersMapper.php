<?php

declare(strict_types=1);

namespace App\Mapper;

use App\ApiResource\HeartParametersResource;
use App\Entity\HeartParameters;

readonly class HeartParametersMapper
{
    public function mapEntityToResource(HeartParameters $heartParameters): HeartParametersResource
    {
        $resource = new HeartParametersResource();
        $resource->id = $heartParameters->getId();
        $resource->arm = $heartParameters->getArm()->value;
        $resource->heartbeat = $heartParameters->getHeartBeat();
        $resource->systola = $heartParameters->getSystola();
        $resource->diastola = $heartParameters->getDiastola();
        $resource->datetime = $heartParameters->getDatetime()
            ->setTimezone(new \DateTimeZone('UTC'))
            ->format(\DateTimeInterface::RFC3339);

        return $resource;
    }
}
