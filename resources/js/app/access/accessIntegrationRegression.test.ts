/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { USE_PERMISSION, USE_REGISTER_PATH } from '@/modules/vehicle-rental/vehicleUse';
import { RENTAL_REPORTS_PATH, RENTAL_REPORTS_PERMISSION } from '@/modules/vehicle-rental/rentalReportsApi';
import { TENANT_MODULE_CODE } from './tenantModules';
import { describe, expect, it } from 'vitest';
import { inventoryPermissions } from '@/modules/inventory/inventoryPermissions';
import { sellingPermissions } from '@/modules/selling/sellingPermissions';
import { financePermissions } from '@/modules/finance/financePermissions';
import { hrPermissions } from '@/modules/hr/hrPermissions';
import { uomPermissions } from '@/modules/uom/uomPermissions';
import { tenantWorkspaceNavigationSections } from '@/app/navigation/tenantWorkspaceNavigation';
import { filterNavigation } from '@/app/navigation/navigationUtils';
import { resolveTenantRouteEntitlement } from './resolvedRouteEntitlements';

function visibleItemLabels(permissions: string[], enabledModules: string[]): string[] {
    return filterNavigation(tenantWorkspaceNavigationSections, {
        tenantId: 10,
        isPlatformOperator: false,
        organizationUnitId: 20,
        roles: [],
        permissions,
        permissionsLoaded: true,
        enabledModules,
        enabledModulesLoaded: true,
    }).flatMap((section) => section.items.flatMap((item) => (
        item.type === 'module'
            ? [item.label, ...item.children.map((child) => child.label)]
            : [item.label]
    )));
}

describe('tenant access integration regressions', () => {
    it('uses the reporting entitlement for Vehicle Rental report deep links', () => {
        expect(resolveTenantRouteEntitlement(RENTAL_REPORTS_PATH)?.permissions).toEqual([RENTAL_REPORTS_PERMISSION]);
        expect(resolveTenantRouteEntitlement(`${RENTAL_REPORTS_PATH}/rental-revenue`)?.permissions).toEqual([RENTAL_REPORTS_PERMISSION]);
    });

    it('exposes Vehicle Use independently while retaining feature and route permission gates', () => {
        const labels = visibleItemLabels([USE_PERMISSION.view], [TENANT_MODULE_CODE.VEHICLE_RENTAL]);
        expect(labels).toContain('Vehicle Rental');
        expect(labels).toContain('Vehicle Use Register');
        expect(labels).not.toContain('Customer Agreements');
        expect(visibleItemLabels([], [TENANT_MODULE_CODE.VEHICLE_RENTAL])).not.toContain('Vehicle Use Register');
        expect(visibleItemLabels([USE_PERMISSION.view], [])).not.toContain('Vehicle Use Register');
        expect(resolveTenantRouteEntitlement(USE_REGISTER_PATH)?.permissions).toEqual([USE_PERMISSION.view]);
        expect(resolveTenantRouteEntitlement(USE_REGISTER_PATH)?.requiresOrganizationUnit).toBe(true);
    });

    it('does not expose Inventory without an Inventory permission', () => {
        expect(visibleItemLabels([], ['inventory'])).not.toContain('Inventory');
        expect(visibleItemLabels([inventoryPermissions.stockView], ['inventory'])).toContain('Inventory');
        expect(resolveTenantRouteEntitlement('/inventory')?.permissions).toContain(inventoryPermissions.stockView);
    });

    it('exposes UOM workspaces only for their owning permissions', () => {
        const labels = visibleItemLabels([uomPermissions.view], []);

        expect(labels).toContain('Units of Measure');
        expect(labels).toContain('Units');
        expect(labels).not.toContain('Create Unit');
        expect(resolveTenantRouteEntitlement('/uoms/create')?.permissions).toEqual([uomPermissions.create]);
    });

    it('exposes HR master data independently from employee access', () => {
        const labels = visibleItemLabels([hrPermissions.masterDataView], ['hr']);

        expect(labels).toContain('Human Resources');
        expect(labels).toContain('Departments');
        expect(labels).not.toContain('Employees');
    });

    it('requires a financial source-view permission for vouchers', () => {
        expect(visibleItemLabels([], [])).not.toContain('Vouchers');
        expect(visibleItemLabels([financePermissions.journalsView], ['finance'])).toContain('Vouchers');
        expect(resolveTenantRouteEntitlement('/vouchers')?.permissions).toContain(financePermissions.journalsView);
    });

    it('shows Selling only when its supporting modules and permission are enabled', () => {
        const modules = ['selling', 'customer', 'item', 'inventory', 'invoice', 'warehouse'];

        expect(visibleItemLabels([sellingPermissions.salesView], modules)).toContain('Selling');
        expect(visibleItemLabels([sellingPermissions.salesView], modules)).toContain('Selling List');
        expect(visibleItemLabels([sellingPermissions.salesView], modules.filter((module) => module !== 'invoice'))).not.toContain('Selling');
        expect(visibleItemLabels([], modules)).not.toContain('Selling');
    });
});
