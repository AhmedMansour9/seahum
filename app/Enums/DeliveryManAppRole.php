<?php

namespace App\Enums;

enum DeliveryManAppRole: string
{
    case DeliveryMan = 'delivery_man';
    case CustomerService = 'customer_service';
    case Admin = 'admin';
    case WarehouseSupervisor = 'warehouse_supervisor';

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    public function isStaff(): bool
    {
        return $this !== self::DeliveryMan;
    }

    /**
     * Order statuses this role may set from the staff screens; null means any status.
     * The warehouse supervisor only packs orders and hands them to the delivery man.
     *
     * @return array<int, string>|null
     */
    public function getAllowedOrderStatuses(): ?array
    {
        return $this === self::WarehouseSupervisor ? ['processing', 'out_for_delivery'] : null;
    }
}
