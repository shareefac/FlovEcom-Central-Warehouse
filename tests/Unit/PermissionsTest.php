<?php

declare(strict_types=1);

namespace CW\Tests\Unit;

use CW\Auth\Permissions;
use CW\CwException;
use CW\Documents\Documents;
use CW\Mapping\DecisionService;
use CW\Ui\Kernel;
use CW\Ui\Words;
use PHPUnit\Framework\TestCase;

/**
 * The one permission map (I11, I12, I14, I16): every role and permission it names exists, the screens not built yet are
 * no routes (the Dashboard names them), and admin never posts, reviews or decides. The navigation built from it (every page a
 * real route guarded by the same permission, the owner's acceptance test of three different menus) is SectionsTest.
 */
final class PermissionsTest extends TestCase
{
    private const ROLES = ['viewer', 'mapper', 'mapping_lead', 'warehouse', 'manager', 'admin', 'buyer', 'purchasing_manager',
        'goods_in', 'purchasing_desk', 'stock_controller', 'reviewer', 'accountant', 'auditor', 'people_manager', 'finance', 'delivery_bills', 'expenses',
        'owner_view', 'bond_keeper'];

    public function testTheFifteenRolesAndTheirDescriptionsAndGroups(): void
    {
        self::assertSame(self::ROLES, Permissions::ROLES);
        self::assertSame(Permissions::ROLES, DecisionService::ROLES, 'kept as an alias');
        self::assertSame(Permissions::ROLES, array_keys(Permissions::DESCRIPTIONS));
        foreach (Permissions::DESCRIPTIONS as $role => $text) {
            self::assertNotSame('', trim($text), $role);
        }
        $grouped = array_merge(...array_values(Permissions::ROLE_GROUPS));
        sort($grouped);
        $all = Permissions::ROLES;
        sort($all);
        self::assertSame($all, $grouped, 'every role in exactly one group of the People form');
        self::assertSame(['Linking', 'Purchasing and receiving', 'Stock', 'Review and finance', 'Admin'], array_keys(Permissions::ROLE_GROUPS));

        // The ENUM of staff_role is exactly this list, in this order: 0007's fourteen, then 0069 added people_manager at the end.
        $enum = static function (string $file): array {
            $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/migrations/' . $file);
            self::assertSame(1, preg_match("/\\brole\\s+ENUM\\(([^)]*)\\)/", $sql, $m), $file);
            return array_map(static fn (string $v): string => trim($v, " '\n"), explode(',', $m[1]));
        };
        self::assertSame(array_slice(Permissions::ROLES, 0, 14), $enum('0007_staff_roles.sql'));
        self::assertSame(array_slice(Permissions::ROLES, 0, 15), $enum('0069_people_manager.sql'));
        self::assertSame('people_manager', Permissions::ROLES[14], 'added at the end: the stored values keep their numbers');
        // 0074 (profit step 1, docs/decisions.md PR23): finance after it, at the end again.
        self::assertSame(array_slice(Permissions::ROLES, 0, 16), $enum('0074_profit.sql'));
        self::assertSame('finance', Permissions::ROLES[15]);
        // CW-1198 (0088, OV2): and the business owner's job (added on the read too: REQUIRED, as production's stored row names finance only).
        self::assertSame(['finance', 'owner_view'], Permissions::MAP['profit.view'], 'nobody else sees the profit until the owner says who');
        self::assertSame(['owner_view'], Permissions::REQUIRED['profit.view']);
        // 0077 (delivery bills, docs/decisions.md DL15): delivery_bills after it, at the end again; Finance also looks at the delivery bills.
        self::assertSame(array_slice(Permissions::ROLES, 0, 17), $enum('0077_delivery_bills.sql'));
        self::assertSame('delivery_bills', Permissions::ROLES[16]);
        // 0079 (expenses, CW-1150, docs/decisions.md EX): expenses after it, at the end again; Finance also looks at the expenses.
        self::assertSame(array_slice(Permissions::ROLES, 0, 18), $enum('0079_expenses.sql'));
        self::assertSame('expenses', Permissions::ROLES[17]);
        // 0088 (CW-1198, docs/decisions.md OV1): owner_view after it, at the end again.
        self::assertSame(array_slice(Permissions::ROLES, 0, 19), $enum('0088_owner_view.sql'));
        self::assertSame('owner_view', Permissions::ROLES[18]);
        // CW-1279 (0107, docs/decisions.md BW6): bond_keeper after it, at the end again. It holds the bond's view and record only (its own
        // ceiling, switch and pages are the pages' build) and is in no other job's list: not EVERYONE (no Home, items, stock or settings pages).
        self::assertSame(Permissions::ROLES, $enum('0107_bonded_warehouse.sql'));
        self::assertSame('bond_keeper', Permissions::ROLES[19]);
        // CW-1279 (B3, BW21, BW22): a limited job with its own ceiling and its own switch: on, exactly its two; off, nothing; the business
        // owner's switch alone never opens it, nor the other way round.
        Permissions::useLimitedSwitches(['bond_keeper' => true]);
        self::assertSame(['bond.view', 'bond.record'], Permissions::permissionsOf(['bond_keeper']));
        self::assertSame([], Permissions::permissionsOf(['owner_view']), 'the keeper\'s switch does not open the owner\'s job');
        Permissions::useLimitedSwitches(['owner_view' => true]);
        self::assertSame([], Permissions::permissionsOf(['bond_keeper']), 'the owner\'s switch does not open the keeper\'s job');
        self::assertSame(['profit.view', 'delivery.view', 'expenses.view'], Permissions::permissionsOf(['owner_view']));
        Permissions::useLimited(false);
        self::assertSame([], Permissions::permissionsOf(['bond_keeper']));
        self::assertContains('bond_keeper', Permissions::LIMITED);
        self::assertSame(['owner_view' => Permissions::OWNER_VIEW_TASKS, 'bond_keeper' => ['bond.view', 'bond.record']], Permissions::LIMITED_TASKS);
        self::assertSame(['stock_controller', 'bond_keeper'], Permissions::MAP['bond.record']);
        self::assertSame(['stock_controller'], Permissions::MAP['bond.setup']);
        self::assertSame(['stock_controller'], Permissions::MAP['bond.correct']);
        self::assertNotContains('bond_keeper', Permissions::EVERYONE);
        foreach (['bond.view', 'bond.record', 'bond.setup', 'bond.correct'] as $perm) {
            self::assertNotContains($perm, Permissions::LOCKED, "{$perm}: a stored row (0107), the Roles page may move it");
            if (!Permissions::isReadOnly($perm)) {
                self::assertNotContains('admin', Permissions::sanitise($perm, ['admin', 'stock_controller']), "{$perm}: admin never acts");
            }
            self::assertNotContains('people_manager', Permissions::sanitise($perm, ['people_manager', 'stock_controller']), "{$perm}: never the People manager");
        }
        self::assertSame(['catalogue.view', 'reference.view', 'profit.view', 'delivery.view', 'expenses.view', 'papers.view'], Permissions::permissionsOf(['finance']),
            'Finance looks at the profit, the delivery bills and the expenses (and, CW-1198 OV7, their scans and deleted records) and nothing else');
        self::assertSame(['finance', 'expenses', 'owner_view'], Permissions::MAP['expenses.view']);
        self::assertSame(['expenses'], Permissions::MAP['expenses.edit'], 'only the new job adds, changes and deletes expenses and regular costs');
        self::assertSame(['catalogue.view', 'reference.view', 'expenses.view', 'expenses.edit', 'papers.view'], Permissions::permissionsOf(['expenses']),
            'the new job sees no profit (CW-1198 OV7: it opens the scans it adds)');
        self::assertNotContains('expenses', Permissions::LOOK_ONLY, 'it acts');
        self::assertSame(['locked'], Permissions::problems('expenses.edit', ['admin']));
        self::assertSame(['locked'], Permissions::problems('expenses.view', ['finance', 'expenses', 'viewer']));
        self::assertSame(['expenses'], Permissions::sanitise('expenses.edit', ['warehouse', 'finance']));
        self::assertSame(['finance', 'expenses', 'owner_view'], Permissions::sanitise('expenses.view', ['viewer']));
        self::assertSame(['finance', 'delivery_bills', 'owner_view'], Permissions::MAP['delivery.view']);
        self::assertSame(['delivery_bills'], Permissions::MAP['delivery.upload'], 'only the new job uploads, replaces and undoes a bill');
        self::assertSame(['catalogue.view', 'reference.view', 'delivery.view', 'delivery.upload'], Permissions::permissionsOf(['delivery_bills']),
            'the new job sees no profit');
        self::assertNotContains('delivery_bills', Permissions::LOOK_ONLY, 'it acts');
        self::assertSame(['locked'], Permissions::problems('delivery.upload', ['admin']), 'admin never uploads (I12): it gives the job');
        // The owner's decision (the final review, astra item 1; DL31): both are locked to their jobs, whatever the Roles page or a stored row says.
        self::assertSame(['locked'], Permissions::problems('delivery.upload', ['warehouse', 'delivery_bills']));
        self::assertSame(['locked'], Permissions::problems('delivery.view', ['finance', 'delivery_bills', 'viewer']));
        self::assertSame(['delivery_bills'], Permissions::sanitise('delivery.upload', ['warehouse', 'finance']));
        self::assertSame(['finance', 'delivery_bills', 'owner_view'], Permissions::sanitise('delivery.view', ['viewer']));
    }

    public function testEveryRoleOfTheMapIsKnownAndTheMappingRolesAreUnchanged(): void
    {
        foreach (Permissions::MAP as $perm => $roles) {
            self::assertMatchesRegularExpression('/^[a-z]+\.[a-z]+$|^doc\.(PO|GRN|SINV|DN|CNT|ADJ|WO|TRD|TRB|SIN|SOUT|TRF|REL|RPK|SCN)\.post$/D', $perm); // RPK: pack B; SCN: pack C; TRB: CW-1259
            self::assertNotSame([], $roles, $perm);
            self::assertSame([], array_values(array_diff($roles, Permissions::ROLES)), "{$perm}: unknown role");
            self::assertSame(array_values(array_unique($roles)), $roles, $perm);
        }
        foreach (['PO', 'GRN', 'SINV', 'DN', 'CNT', 'ADJ', 'WO', 'TRD'] as $type) {
            self::assertArrayHasKey("doc.{$type}.post", Permissions::MAP);
        }
        // The linking rules keep their meaning (DecisionService checks these permissions).
        self::assertSame(DecisionService::DECIDERS, Permissions::MAP['mapping.decide']);
        self::assertSame([DecisionService::LEAD], Permissions::MAP['mapping.approve']);
        // Every job but the limited ones (CW-1198, OV2: the business owner's job has no Home, items, stock or settings pages).
        self::assertSame(Permissions::EVERYONE, Permissions::MAP['catalogue.view']);
        self::assertSame(Permissions::EVERYONE, Permissions::MAP['reference.view']);
        self::assertSame(array_values(array_diff(Permissions::ROLES, Permissions::LIMITED, [Permissions::BOND_KEEPER])), Permissions::EVERYONE);
        foreach (['buyer', 'purchasing_manager', 'goods_in', 'purchasing_desk', 'stock_controller', 'reviewer', 'accountant'] as $new) {
            self::assertFalse(Permissions::can([$new], 'linking.view'), "{$new} never had the linking screens");
        }
    }

    /** The screens not built yet are named on the Dashboard (Words::COMING_LATER) and are no routes yet. The navigation: SectionsTest. */
    public function testTheScreensNotBuiltYetAreNoRoutes(): void
    {
        $kernel = new Kernel(static fn (): never => throw new \RuntimeException('no database'), static fn (): ?string => null, static function (): void {
        });
        $gets = [];
        foreach ($kernel->router()->routes() as $route) {
            if ($route->method === 'GET') {
                $gets[$route->pattern] = $route->access;
            }
        }
        foreach (Permissions::COMING_LATER as $later) {
            self::assertArrayHasKey($later['perm'], Permissions::MAP);
            self::assertArrayHasKey($later['key'], Words::COMING_LATER);
            self::assertNotContains($later['perm'], array_values($gets), "{$later['key']}: no screen yet");
        }
    }

    /** Phase I-2 (I40): suppliers, purchase orders, the reorder list. */
    public function testThePurchasingPermissionsOfPhaseI2(): void
    {
        self::assertSame(['buyer', 'purchasing_manager', 'goods_in', 'purchasing_desk', 'stock_controller', 'reviewer', 'accountant', 'auditor', 'manager'],
            Permissions::MAP['suppliers.view']);
        self::assertSame(['buyer', 'purchasing_manager'], Permissions::MAP['suppliers.manage']);
        self::assertSame(['reviewer'], Permissions::MAP['suppliers.approve']);
        self::assertSame(['buyer', 'purchasing_manager', 'goods_in', 'purchasing_desk', 'reviewer', 'accountant', 'auditor', 'manager'],
            Permissions::MAP['purchasing.view']);
        self::assertSame(['buyer', 'purchasing_manager', 'reviewer', 'auditor', 'manager'], Permissions::MAP['reorder.view']);
        self::assertSame(['buyer', 'purchasing_manager'], Permissions::MAP['reorder.manage']);
        self::assertSame(['buyer', 'purchasing_manager'], Permissions::MAP['doc.PO.post'], 'unchanged: drafting, approving, sending ... a PO');
        // The person who changes a supplier never approves one, unless they also hold reviewer (then the supplier's own rule decides).
        self::assertSame([], array_intersect(Permissions::MAP['suppliers.manage'], Permissions::MAP['suppliers.approve']));
        self::assertTrue(Permissions::can(['buyer', 'reviewer'], 'suppliers.approve'));
    }

    /** The company details printed on POs (I90, provisional): everyone reads, a reviewer changes and confirms, never admin. */
    public function testTheCompanyDetailsPermissions(): void
    {
        self::assertSame(['reviewer'], Permissions::MAP['company.edit']);
        self::assertSame(['reviewer'], Permissions::MAP['company.confirm']);
        foreach (Permissions::ROLES as $role) {
            self::assertSame($role === 'reviewer', Permissions::can([$role], 'company.edit'), $role);
            self::assertSame($role === 'reviewer', Permissions::can([$role], 'company.confirm'), $role);
            self::assertSame(!in_array($role, [...Permissions::LIMITED, Permissions::BOND_KEEPER], true), Permissions::can([$role], 'reference.view'),
                "{$role} reads the company details (CW-1198: not the business owner's job; CW-1279: not the bond keeper's)");
        }
        self::assertTrue(Permissions::can(['reviewer', 'mapping_lead'], 'company.edit'), "the owner's roles on staging");
    }

    /** The item card (IM3, I109, provisional): everyone reads cards and barcodes; the catalogue team changes them; never admin. */
    public function testTheItemCardPermissions(): void
    {
        self::assertSame(['mapping_lead', 'stock_controller', 'purchasing_manager'], Permissions::MAP['catalogue.edit']);
        foreach (Permissions::ROLES as $role) {
            self::assertSame(in_array($role, ['mapping_lead', 'stock_controller', 'purchasing_manager'], true), Permissions::can([$role], 'catalogue.edit'), $role);
            self::assertSame(!in_array($role, [...Permissions::LIMITED, Permissions::BOND_KEEPER], true), Permissions::can([$role], 'catalogue.view'),
                "{$role} reads item cards (CW-1198: not the business owner's job; CW-1279: not the bond keeper's)");
        }
        self::assertFalse(Permissions::can(['admin', 'stock_controller'], 'catalogue.edit'), 'a set breaking the admin rule is read fail-closed');
    }

    public function testAdminNeverPostsReviewsOrDecides(): void
    {
        $sets = [['admin'], ['admin', 'viewer'], ['admin', 'accountant'], ['admin', 'auditor'], ['admin', 'viewer', 'accountant', 'auditor']];
        foreach ($sets as $set) {
            foreach (Permissions::permissionsOf($set) as $perm) {
                self::assertDoesNotMatchRegularExpression('/^(doc\.|mapping\.|documents\.(review|approve)$|suppliers\.(manage|approve)$|reorder\.manage$|company\.|catalogue\.edit$)/',
                    $perm, implode('+', $set));
            }
            self::assertTrue(Permissions::can($set, 'staff.manage'));
            foreach (['suppliers.manage', 'suppliers.approve', 'reorder.manage', 'doc.PO.post', 'company.edit', 'company.confirm', 'catalogue.edit'] as $perm) {
                self::assertFalse(Permissions::can($set, $perm), implode('+', $set) . " never holds {$perm}");
            }
        }
        // The owner's decision of 8 Oct 2026 (Y1): admin also changes settings, rules and lists, reads the audit log and looks at the
        // websites and the safety checks. It overrides I12 for those only: still no doc.*, mapping.*, review or approval.
        self::assertSame(['catalogue.view', 'linking.view', 'staff.view', 'staff.manage', 'reference.view', 'settings.manage', 'audit.view', 'system.view'],
            Permissions::permissionsOf(['admin']));
        self::assertFalse(Permissions::can(['admin'], 'staff.approve'), 'admin never gives the OK of a grant of Admin or Reviewer');
        // A set that breaks the rule (only admin SQL can write one) is read fail-closed: the conflicting roles count for nothing.
        self::assertFalse(Permissions::can(['admin', 'mapper'], 'mapping.decide'));
        self::assertFalse(Permissions::can(['admin', 'reviewer'], 'documents.review'));
        self::assertFalse(Permissions::can(['admin', 'buyer'], 'doc.PO.post'));
        self::assertFalse(Permissions::can(['admin', 'buyer'], 'suppliers.manage'));
        self::assertFalse(Permissions::can(['admin', 'reviewer'], 'suppliers.approve'));
        self::assertFalse(Permissions::can(['admin', 'reviewer'], 'company.edit'), 'admin never changes the company details (I90, I12)');
        self::assertFalse(Permissions::can(['admin', 'reviewer'], 'company.confirm'));
        self::assertTrue(Permissions::can(['admin', 'buyer'], 'staff.manage'));
        self::assertTrue(Permissions::can(['admin', 'auditor', 'buyer'], 'accounts.view'), 'the compatible roles still count');
        self::assertTrue(Permissions::can(['mapper', 'reviewer'], 'mapping.decide'), 'without admin, every role counts');
    }

    /**
     * The set-it-yourself pack (0019; docs/decisions.md Y1): settings, rules and lists are changed by an admin AND a reviewer (the
     * owner and Fazil); the audit log is read by those who check and the admin; the websites and the safety checks are looked at; a
     * grant of Admin or Reviewer is given its OK by a reviewer. The owner's account (Admin + Reviewer + Matching lead) changes
     * settings through its Admin job.
     */
    public function testTheSetItYourselfPermissions(): void
    {
        self::assertSame(['admin', 'reviewer'], Permissions::MAP['settings.manage']);
        self::assertSame(['admin', 'reviewer', 'auditor', 'accountant'], Permissions::MAP['audit.view']);
        self::assertSame(['admin', 'reviewer', 'auditor', 'manager'], Permissions::MAP['system.view']);
        self::assertSame(['reviewer'], Permissions::MAP['staff.approve']);
        self::assertTrue(Permissions::can(['admin', 'mapping_lead', 'reviewer'], 'settings.manage'), 'the owner\'s account, through Admin');
        self::assertTrue(Permissions::can(['admin', 'mapping_lead', 'reviewer'], 'audit.view'));
        self::assertFalse(Permissions::can(['admin', 'mapping_lead', 'reviewer'], 'staff.approve'), 'its Reviewer job is off while it has Admin');
        self::assertTrue(Permissions::can(['mapping_lead', 'reviewer'], 'staff.approve'));
        foreach (['buyer', 'mapper', 'mapping_lead', 'stock_controller', 'auditor', 'accountant', 'viewer', 'manager'] as $role) {
            self::assertFalse(Permissions::can([$role], 'settings.manage'), "{$role} never changes settings");
        }
        self::assertTrue(Permissions::can(['auditor'], 'audit.view'));
        self::assertFalse(Permissions::can(['buyer'], 'audit.view'));
    }

    /**
     * The People manager (0069; docs/decisions.md PM1-PM4; the owner, 16 Nov 2026: "i want you to build the option to create users, admin
     * roles etc for my cw account"): it adds people, gives and takes their jobs, switches them on and off and resets their sign-in, and does
     * nothing else; unlike Admin it may go with any working job, so the owner keeps posting and reviewing. It is not Admin: every "never
     * admin" rule (mayPost, the read fail-closed of an admin set) stays as it was, and Admin still goes only with the look-only jobs.
     */
    public function testThePeopleManagerManagesPeopleAndNothingElse(): void
    {
        self::assertSame(['catalogue.view', 'staff.view', 'staff.manage', 'reference.view', 'deliveries.cancel'], Permissions::permissionsOf(['people_manager']),
            'the people screens, what every job reads, and (CW-1277, GV26) the owners\' cancel of anyone\'s draft delivery');
        // GV26: on its own it does nothing: cancelling is a goods-in act (doc.GRN.post), which the People manager alone does not hold.
        self::assertFalse(Permissions::can(['people_manager'], 'doc.GRN.post'));
        self::assertSame(Permissions::PEOPLE_MANAGER_TASKS, Permissions::permissionsOf(['people_manager']));
        foreach (['staff.approve', 'settings.manage', 'audit.view', 'system.view', 'linking.view', 'documents.view', 'accounts.view', 'sales.view'] as $perm) {
            self::assertFalse(Permissions::can(['people_manager'], $perm), "people_manager never holds {$perm}");
        }
        self::assertContains('people_manager', Permissions::ROLE_GROUPS['Admin'], 'on the People form next to Admin (Staff access)');
        self::assertNotContains('people_manager', Permissions::ADMIN_COMPATIBLE, 'I12 unchanged: admin goes only with the look-only jobs');
        self::assertSame(['viewer', 'accountant', 'auditor'], Permissions::ADMIN_COMPATIBLE);

        // The owner's account on production: his five jobs, then People manager. Every job keeps working, and he manages people.
        $owner = Permissions::checkRoleSet(['stock_controller', 'reviewer', 'purchasing_manager', 'mapping_lead', 'accountant', 'people_manager']);
        self::assertSame(['accountant', 'mapping_lead', 'people_manager', 'purchasing_manager', 'reviewer', 'stock_controller'], $owner);
        self::assertSame([], Permissions::switchedOff($owner), 'nothing is switched off: it is not Admin');
        $without = Permissions::permissionsOf(['stock_controller', 'reviewer', 'purchasing_manager', 'mapping_lead', 'accountant']);
        self::assertSame([], array_values(array_diff($without, Permissions::permissionsOf($owner))), 'he keeps every permission he had');
        // CW-1277 (GV26): and the owners' cancel of anyone's draft delivery (it works beside his doc.GRN.post).
        self::assertSame(['staff.view', 'staff.manage', 'deliveries.cancel'], array_values(array_diff(Permissions::permissionsOf($owner), $without)),
            'and gains the people screens and the owners\' cancel');
        foreach (['ADJ', 'PO', 'GRN', 'SINV', 'WO', 'CNT'] as $type) {
            self::assertTrue(Documents::mayPost($owner, $type), "the owner still posts {$type}");
            self::assertFalse(Documents::mayPost(['people_manager'], $type), "people_manager alone never posts {$type}");
        }
        foreach (['documents.review', 'documents.approve', 'staff.approve', 'mapping.approve', 'suppliers.approve', 'company.confirm'] as $perm) {
            self::assertTrue(Permissions::can($owner, $perm), "the owner still holds {$perm}");
        }
        self::assertFalse(Permissions::blockedByAdmin($owner, 'documents.review'));

        // With any working job; never with Admin (it would add nothing, and Admin goes only with the look-only jobs, I12).
        foreach (array_diff(Permissions::ROLES, ['admin', 'people_manager'], Permissions::LIMITED) as $role) { // CW-1198: the owner's job goes alone
            self::assertSame(Permissions::ordered([$role, 'people_manager']), Permissions::ordered(Permissions::checkRoleSet([$role, 'people_manager'])), $role);
        }
        $e = self::refused(422, 'role_conflict', static fn () => Permissions::checkRoleSet(['admin', 'people_manager']));
        self::assertSame(['people_manager'], $e->detail['conflict']);
        self::assertSame(['people_manager'], Permissions::switchedOff(['admin', 'people_manager']), 'a set only admin SQL can write: read fail-closed as before');
        self::assertTrue(Permissions::can(['admin', 'people_manager'], 'staff.manage'), 'a set only admin SQL can write still manages people (through Admin)');
        self::assertTrue(Permissions::can(['admin'], 'staff.manage'), 'Admin keeps managing people');
        self::assertSame(['admin', 'people_manager'], Permissions::MAP['staff.manage']);
        self::assertSame(['admin', 'auditor', 'people_manager'], Permissions::MAP['staff.view']);
    }

    public function testCheckRoleSet(): void
    {
        foreach ([['admin', 'buyer'], ['admin', 'reviewer'], ['admin', 'mapping_lead'], ['auditor', 'admin', 'stock_controller', 'viewer']] as $set) {
            $e = self::refused(422, 'role_conflict', static fn () => Permissions::checkRoleSet($set));
            self::assertStringStartsWith('admin cannot be combined with ', $e->getMessage());
            self::assertStringContainsString('never posts, reviews or decides', $e->getMessage());
        }
        $e = self::refused(422, 'role_conflict', static fn () => Permissions::checkRoleSet(['admin', 'reviewer', 'buyer', 'viewer']));
        self::assertSame('admin cannot be combined with buyer, reviewer: the person who manages people and roles never posts, reviews or decides', $e->getMessage());
        self::assertSame(['buyer', 'reviewer'], $e->detail['conflict']);
        self::refused(422, 'no_roles', static fn () => Permissions::checkRoleSet([]));
        self::refused(400, 'bad_role', static fn () => Permissions::checkRoleSet(['boss']));
        self::refused(400, 'bad_role', static fn () => Permissions::checkRoleSet(['buyer', 'Buyer']));
        self::refused(400, 'bad_role', static fn () => Permissions::checkRoleSet([1]));
        self::refused(400, 'bad_role', static fn () => Permissions::checkRoleSet(['']));
        self::assertSame(['accountant', 'admin', 'auditor', 'viewer'], Permissions::checkRoleSet(['viewer', 'admin', 'auditor', 'accountant', 'admin']));
        self::assertSame(['buyer', 'reviewer'], Permissions::checkRoleSet(['reviewer', 'buyer', 'reviewer']), 'deduped and sorted');
    }

    /** IM10 (I158): the selling-mode switch, provisional: the desk, the purchasing manager, the stock controller, the manager; never admin. */
    public function testTheSellingModeSwitch(): void
    {
        self::assertSame(['purchasing_desk', 'purchasing_manager', 'stock_controller', 'manager'], Permissions::MAP['modes.set']);
        self::assertFalse(Permissions::can(['admin'], 'modes.set'));
        self::assertFalse(Permissions::can(['buyer'], 'modes.set'));
        self::assertTrue(Permissions::can(['manager'], 'modes.set'));
    }

    public function testAnUnknownPermissionFailsLoudly(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Permissions::can(['admin'], 'staff.mange');
    }

    /** What the Dashboard's "Coming later" names for each job (the screens not built yet). */
    public function testComingLaterNamesTheScreensNotBuiltYet(): void
    {
        self::assertSame([], Permissions::comingLater(['purchasing_desk']), 'receiving is built, supplier invoices and returns since pack C, hand-overs since pack H');
        self::assertSame([], Permissions::comingLater(['goods_in']));
        self::assertSame([], Permissions::comingLater(['buyer']));
        self::assertSame([], Permissions::comingLater(['stock_controller']), 'adjustments are built (pack A1), stock counts too (pack A2a)');
        self::assertSame([], Permissions::comingLater(['warehouse']));
    }

    /** Admin switches the working roles off (I12, read fail-closed): the screens say which, and which page Admin alone keeps from them. */
    public function testSwitchedOffRoles(): void
    {
        self::assertSame(['mapping_lead', 'reviewer'], Permissions::switchedOff(['admin', 'mapping_lead', 'reviewer']), "the owner's staging account");
        self::assertSame([], Permissions::switchedOff(['admin', 'viewer', 'accountant', 'auditor']), 'the compatible roles still work');
        self::assertSame([], Permissions::switchedOff(['mapping_lead', 'reviewer']), 'without admin nothing is off');
        self::assertSame([], Permissions::switchedOff([]));
        self::assertSame(['buyer'], Permissions::switchedOff(['admin', 'auditor', 'buyer']));
        foreach (Permissions::switchedOff(['admin', 'mapping_lead', 'reviewer']) as $off) {
            foreach (Permissions::permissionsOf([$off]) as $perm) {
                if (!Permissions::can(['admin'], $perm)) {
                    self::assertFalse(Permissions::can(['admin', 'mapping_lead', 'reviewer'], $perm), "{$off}: {$perm} is really off");
                }
            }
        }
        self::assertTrue(Permissions::blockedByAdmin(['admin', 'mapping_lead', 'reviewer'], 'documents.review'));
        self::assertTrue(Permissions::blockedByAdmin(['admin', 'mapping_lead', 'reviewer'], 'mapping.approve'));
        self::assertFalse(Permissions::blockedByAdmin(['admin', 'mapping_lead', 'reviewer'], 'linking.view'), 'admin opens it anyway');
        self::assertFalse(Permissions::blockedByAdmin(['admin', 'mapping_lead', 'reviewer'], 'doc.PO.post'), 'none of the roles would hold it');
        self::assertFalse(Permissions::blockedByAdmin(['buyer'], 'documents.review'));
    }

    private static function refused(int $status, string $code, callable $fn): CwException
    {
        try {
            $fn();
        } catch (CwException $e) {
            self::assertSame([$status, $code], [$e->httpStatus, $e->errorCode], $e->getMessage());
            return $e;
        }
        self::fail("expected {$status} {$code}");
    }
}
