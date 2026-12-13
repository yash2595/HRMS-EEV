<?php

namespace App\Policies;

use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\User;
use App\Services\Employees\EmployeeScopedAuthorization;
use App\Services\Employees\WorkspaceContext;

class EmployeeDocumentPolicy
{
    public function __construct(
        private readonly EmployeeScopedAuthorization $scope,
        private readonly WorkspaceContext $workspace,
    ) {}

    public function upload(User $actor, Employee $employee): bool
    {
        return $this->allows($actor, $employee, 'upload');
    }

    public function viewEmploymentDocuments(User $actor, Employee $employee): bool
    {
        return $this->allows($actor, $employee, 'download');
    }

    public function viewEmploymentRequirements(User $actor, Employee $employee): bool
    {
        if ((int) $employee->user_id === (int) $actor->id) {
            return $this->scope->containsEmployee($actor, 'employees.documents.download-own', (int) $employee->id, ['self']);
        }

        return $this->isHrWorkspace($actor)
            && $this->scope->containsEmployee($actor, 'employees.documents.requirements.manage', (int) $employee->id, ['organization'])
            && $this->scope->containsEmployee($actor, 'employees.documents.salary.manage', (int) $employee->id, ['organization']);
    }

    public function manageEmploymentRequirements(User $actor, Employee $employee): bool
    {
        return $this->isHrWorkspace($actor)
            && $this->scope->containsEmployee($actor, 'employees.documents.requirements.manage', (int) $employee->id, ['organization'])
            && $this->scope->containsEmployee($actor, 'employees.documents.salary.manage', (int) $employee->id, ['organization']);
    }

    public function viewSalaryDocuments(User $actor, Employee $employee): bool
    {
        if ((int) $employee->user_id === (int) $actor->id) {
            return $this->scope->containsEmployee($actor, 'employees.documents.download-own', (int) $employee->id, ['self']);
        }

        return $this->isHrWorkspace($actor)
            && $this->scope->containsEmployee($actor, 'employees.documents.download.all', (int) $employee->id, ['organization'])
            && $this->scope->containsEmployee($actor, 'employees.documents.salary.manage', (int) $employee->id, ['organization']);
    }

    public function uploadSalary(User $actor, Employee $employee): bool
    {
        if ((int) $employee->user_id === (int) $actor->id) {
            return $this->scope->containsEmployee($actor, 'employees.documents.upload-own', (int) $employee->id, ['self']);
        }

        return $this->isHrWorkspace($actor)
            && $this->scope->containsEmployee($actor, 'employees.documents.upload.all', (int) $employee->id, ['organization'])
            && $this->scope->containsEmployee($actor, 'employees.documents.salary.manage', (int) $employee->id, ['organization']);
    }

    public function uploadCurrentSalary(User $actor, Employee $employee): bool
    {
        return $this->isHrWorkspace($actor)
            && $this->scope->containsEmployee($actor, 'employees.documents.upload.all', (int) $employee->id, ['organization'])
            && $this->scope->containsEmployee($actor, 'employees.documents.salary.manage', (int) $employee->id, ['organization']);
    }

    public function review(User $actor, EmployeeDocument $document, Employee $employee): bool
    {
        if ((int) $document->employee_id !== (int) $employee->id
            || (int) $employee->user_id === (int) $actor->id
            || ! $this->isHrWorkspace($actor)
            || ! $this->scope->containsEmployee($actor, 'employees.documents.review.all', (int) $employee->id, ['organization'])) {
            return false;
        }

        return ! in_array($document->document_type, config('employee-documents.salary_evidence_types', []), true)
            || $this->scope->containsEmployee($actor, 'employees.documents.salary.manage', (int) $employee->id, ['organization']);
    }

    public function download(User $actor, EmployeeDocument $document, Employee $employee): bool
    {
        return $document->verification_status !== 'rejected'
            && (int) $document->employee_id === (int) $employee->id
            && (in_array($document->document_type, config('employee-documents.salary_evidence_types', []), true)
                ? $this->viewSalaryDocuments($actor, $employee)
                : $this->allows($actor, $employee, 'download'));
    }

    private function allows(User $actor, Employee $employee, string $operation): bool
    {
        $role = $this->workspace->activeRoleName($actor);
        if ($role === null) {
            return false;
        }
        if ((int) $employee->user_id === (int) $actor->id) {
            return $this->scope->containsEmployee($actor, 'employees.documents.'.$operation.'-own', (int) $employee->id, ['self']);
        }

        return in_array($role, ['HR', 'Admin'], true)
            && $this->scope->containsEmployee($actor, 'employees.documents.'.$operation.'.all', (int) $employee->id, ['organization']);
    }

    private function isHrWorkspace(User $actor): bool
    {
        return in_array($this->workspace->activeRoleName($actor), ['HR', 'Admin'], true);
    }
}
