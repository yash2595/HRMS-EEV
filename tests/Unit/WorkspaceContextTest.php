<?php

namespace Tests\Unit;

use App\Http\Requests\SwitchWorkspaceRequest;
use App\Services\Employees\WorkspaceContext;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class WorkspaceContextTest extends TestCase
{
    public function test_initial_workspace_preserves_the_accounts_primary_workspace(): void
    {
        $roles = new Collection([
            $this->role(12, 'Admin'),
            $this->role(11, 'Manager'),
            $this->role(10, 'Employee'),
            $this->role(13, 'Team Leader'),
        ]);

        $this->assertSame($roles[0], app(WorkspaceContext::class)->initialRole($roles));
    }

    public function test_initial_workspace_never_selects_an_unassigned_role(): void
    {
        $roles = new Collection([
            $this->role(21, 'Manager'),
            $this->role(22, 'Admin'),
        ]);

        $this->assertSame($roles[1], app(WorkspaceContext::class)->initialRole($roles));
    }

    /**
     * WORKSPACE_ACCESS switch rules for all five roles: the eligible
     * workspaces are the primary role's access list intersected with
     * the roles actually assigned (switching can never reach a role
     * the account does not hold). Manager -> Manager/TL/Employee,
     * Team Leader -> TL/Employee, Admin/HR/Employee are exclusive.
     * eligibleWorkspaceNames is the private map consumer behind
     * workspacesFor()/switch(); HTTP-level switch tests live in
     * AuthenticationApiTest.
     *
     * @param  list<string>  $assigned
     * @param  list<string>  $expected
     */
    #[DataProvider('workspaceAccessCases')]
    public function test_workspace_access_map_for_all_roles(array $assigned, array $expected): void
    {
        $roles = new Collection(array_map(
            fn (string $name, int $index): Role => $this->role(100 + $index, $name),
            $assigned,
            array_keys($assigned),
        ));
        $method = new \ReflectionMethod(WorkspaceContext::class, 'eligibleWorkspaceNames');

        $this->assertSame($expected, $method->invoke(app(WorkspaceContext::class), $roles));
    }

    /** @return array<string, array{0: list<string>, 1: list<string>}> */
    public static function workspaceAccessCases(): array
    {
        return [
            'admin exclusive even with every other role' => [
                ['Admin', 'HR', 'Manager', 'Team Leader', 'Employee'], ['Admin'],
            ],
            'admin alone' => [['Admin'], ['Admin']],
            'hr exclusive over manager chain' => [
                ['HR', 'Manager', 'Team Leader', 'Employee'], ['HR'],
            ],
            'hr alone' => [['HR'], ['HR']],
            'manager switches to tl and employee' => [
                ['Manager', 'Team Leader', 'Employee'], ['Manager', 'Team Leader', 'Employee'],
            ],
            'manager without tl role cannot reach tl workspace' => [
                ['Manager', 'Employee'], ['Manager', 'Employee'],
            ],
            'manager alone' => [['Manager'], ['Manager']],
            'team leader switches to employee' => [
                ['Team Leader', 'Employee'], ['Team Leader', 'Employee'],
            ],
            'team leader alone' => [['Team Leader'], ['Team Leader']],
            'employee exclusive' => [['Employee'], ['Employee']],
            'no recognised role' => [['Auditor'], []],
            'no roles' => [[], []],
        ];
    }

    #[DataProvider('invalidWorkspaceIds')]
    public function test_workspace_switch_identifier_requires_a_positive_integer(mixed $workspaceId): void
    {
        $validator = Validator::make(
            ['workspace_id' => $workspaceId],
            (new SwitchWorkspaceRequest)->rules(),
        );

        $this->assertFalse($validator->passes());
    }

    public static function invalidWorkspaceIds(): array
    {
        return [
            'missing' => [null],
            'zero' => [0],
            'negative' => [-1],
            'non numeric' => ['Manager'],
            'fractional' => [1.5],
            'array' => [[1]],
        ];
    }

    private function role(int $id, string $name): Role
    {
        $role = new Role(['name' => $name, 'guard_name' => 'web']);
        $role->setAttribute($role->getKeyName(), $id);

        return $role;
    }
}
