<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Tests\Data\Entity;

use AnzuSystems\CommonBundle\Domain\ApiUsage\Repository\ApiUsageHourlyRepository;
use AnzuSystems\CommonBundle\Entity\AbstractApiUsageHourly;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: ApiUsageHourlyRepository::class, readOnly: true)]
#[ORM\Table(name: 'api_usage_hourly')]
#[ORM\UniqueConstraint(name: 'UNIQ_hour_key', columns: ['hour', 'channel', 'subject_type', 'subject_id', 'credential_type', 'credential_id', 'operation'])]
#[ORM\Index(name: 'IDX_subjectType_subjectId_channel_hour', columns: ['subject_type', 'subject_id', 'channel', 'hour'])]
#[ORM\Index(name: 'IDX_credentialType_credentialId_channel_hour', columns: ['credential_type', 'credential_id', 'channel', 'hour'])]
class ApiUsageHourly extends AbstractApiUsageHourly
{
}
