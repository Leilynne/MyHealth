<?php

declare(strict_types=1);

namespace App\Mapper;

use App\ApiResource\WeightParametersResource;
use App\Entity\WeightParameters;

readonly class WeightParametersMapper
{
    public function mapEntityToResource(WeightParameters $weightParameters): WeightParametersResource
    {
        $resource = new WeightParametersResource();
        $resource->id = $weightParameters->getId();
        $resource->weight = $weightParameters->getWeight();
        $resource->datetime = $weightParameters->getDatetime()
            ->setTimezone(new \DateTimeZone('UTC'))
            ->format(\DateTimeInterface::RFC3339);

        return $resource;
    }
}
