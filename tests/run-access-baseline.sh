#!/bin/sh
set -eu

repo_root=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
test_image=${SPORTCRM_TEST_IMAGE:-sportcrm-app:latest}
test_vendor=${SPORTCRM_TEST_VENDOR:-$repo_root/vendor}

# Existing image only; no application volumes, network, or persistent database.
exec docker run --rm --pull=never --network none --read-only \
    --tmpfs /tmp:rw,mode=1777 \
    --tmpfs /var/www/html/storage:rw,mode=1777 \
    --tmpfs /var/www/html/bootstrap/cache:rw,mode=1777 \
    --mount "type=bind,src=$repo_root,dst=/var/www/html,readonly" \
    --mount "type=bind,src=$test_vendor,dst=/var/www/html/vendor,readonly" \
    --workdir /var/www/html \
    --env APP_ENV=testing \
    --env APP_KEY=base64:MTIzNDU2Nzg5MDEyMzQ1Njc4OTAxMjM0NTY3ODkwMTI= \
    --entrypoint sh "$test_image" -c '
        mkdir -p storage/framework/views storage/framework/sessions storage/framework/cache/data storage/logs bootstrap/cache
        exec php vendor/bin/phpunit --do-not-cache-result --filter "MultiGymPersonTest|GymPersonMigrationTest|PurchaseAccessTest|PurchaseHdmOperationTest|PurchaseCardHdmStatusTest|PurchasePaymentMethodTest|PartnerReportAccessTest|PartnerMembershipInvoiceTest|PartnerMembershipSaleTest|VisitorServicePermissionTest|VisitorServiceEntryTest|VisitorServiceSuperAdminAccessTest|ScopedStaffRoleTest|ActivityLogScopedOwnerTest|LegacyRoleWriteGuardTest|GymRoleAssignmentConversionTest|GymRolePublicationTest|ScopedUserRoleTransferTest|GymAssignmentPlanTest|GymPermissionContextTest|PermissionContextLifecycleTest|ScopedRoleUniquenessMigrationTest|GymRoleCopyTest|GymRoleIdentityTest|RoleIdentityResolverTest|GymRoleEditorTest|GymRoleDraftSnapshotTest|GymRoleDraftHistoryMigrationTest|GymRoleTemplateTest|GymRoleDraftTest|GymRoleDraftMigrationTest|StaffReadAuthorizationTest|LegacyPermissionPlanTest|LegacyPermissionPlanCompatibilityTest|GymRoleScopeMigrationTest|RoleMigrationReadinessTest|AccessServiceTest|StaffAccessBaselineTest|StaffRoleAssignmentTest|GenericTableAuthorizationTest|TrainerRoleIdentityTest|FounderGymScopeTest|AccessCatalogTest|AccessCatalogCompatibilityTest|GymModuleMigrationTest|GymModuleReadTest|UserRoleOptionsTest|UserListGymColumnTest|UserStatusVersionTest|EntryReportGymScopeTest|DiscountGymOwnershipTest|OwnerSaleManagementTest|TrainerFreezeTest|MembershipPlanScheduleActiveTrainerTest|InactiveTrainerMembershipSaleTest|GymSettingManagementTest|GymLanguageManagementTest|HdmConfigurationManagementTest|FinancialLedgerServiceTest|SalaryPayoutServiceTest|ActivityLogTest"
    '
