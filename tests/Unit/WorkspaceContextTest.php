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
