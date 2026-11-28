<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Audit\Constants;

enum AuditValidationCheck: string
{
    case EventName = 'event_name';
    case EventCategory = 'event_category';
    case SourceModule = 'source_module';
    case SubjectType = 'subject_type';
    case SubjectId = 'subject_id';
    case SubjectReference = 'subject_reference';
    case SourceType = 'source_type';
    case SourceId = 'source_id';
    case SourceReference = 'source_reference';
    case SourceCoPresence = 'source_co_presence';
    case ProducerKey = 'producer_key';
    case PlatformActorType = 'platform_actor_type';
    case PlatformActorIdentity = 'platform_actor_identity';
    case PlatformActorLengths = 'platform_actor_lengths';
    case PlatformImpersonator = 'platform_impersonator';
    case SystemActorType = 'system_actor_type';
    case SystemActorIdentity = 'system_actor_identity';
    case SystemTenantScope = 'system_tenant_scope';
    case SystemOrganizationScope = 'system_organization_scope';
    case SystemApplicationId = 'system_application_id';
    case OwnershipTenantExists = 'ownership_tenant_exists';
    case OwnershipOrganizationScope = 'ownership_organization_scope';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
