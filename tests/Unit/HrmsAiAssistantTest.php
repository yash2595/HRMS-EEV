<?php

namespace Tests\Unit;

use App\Models\User;
use App\Services\Ai\HrmsAiAssistantService;
use App\Services\Ai\LocalOllamaClient;
use App\Services\Ai\PrivatePdfTextExtractor;
use App\Services\Attendance\DailyTcrEvidenceReader;
use App\Services\Calendar\MeetingManagementService;
use App\Services\Employees\EmployeeDocumentService;
use App\Services\Employees\EmployeeScopedAuthorization;
use App\Services\Employees\OnboardingPolicyService;
use App\Services\Projects\ProjectFinanceAuthorization;
use App\Services\Projects\ProjectFinanceService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Tests\TestCase;

class HrmsAiAssistantTest extends TestCase
{
    public function test_local_client_accepts_loopback_and_parses_bounded_json_response(): void
    {
        config(['hrms_ai.enabled' => true, 'hrms_ai.base_url' => 'http://127.0.0.1:11434']);
        Http::fake(['http://127.0.0.1:11434/api/generate' => Http::response(['response' => '{"description":"Recorded work wording."}'])]);

        $result = app(LocalOllamaClient::class)->generate('Rewrite recorded notes.', ['notes' => 'Reviewed example entries.']);

        $this->assertSame(['description' => 'Recorded work wording.'], $result);
        Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'http://127.0.0.1:11434/api/generate'
            && $request['stream'] === false && $request['options']['num_ctx'] === 8192);
    }

    public function test_local_client_rejects_external_urls_and_url_components_that_could_redirect_data(): void
    {
        config(['hrms_ai.enabled' => true]);
        Http::fake();
        foreach ([
            'https://example.com',
            'http://user:pass@127.0.0.1:11434',
            'http://127.0.0.1:11434?target=external',
            'http://127.0.0.1:11434#fragment',
            'http://localhost:11434/other-path',
        ] as $url) {
            config(['hrms_ai.base_url' => $url]);
            try {
                app(LocalOllamaClient::class)->generate('Do not send this outside.', ['synthetic' => true]);
                $this->fail('Expected a non-loopback configuration to be rejected.');
            } catch (ServiceUnavailableHttpException) {
                $this->assertTrue(true);
            }
        }
        Http::assertNothingSent();
    }

    public function test_local_client_fails_closed_when_disabled_or_runtime_fails(): void
    {
        Http::fake();
        config(['hrms_ai.enabled' => false]);
        try {
            app(LocalOllamaClient::class)->generate('Prompt', []);
            $this->fail('Disabled local AI must not run.');
        } catch (ServiceUnavailableHttpException) {
            $this->assertTrue(true);
        }
        config(['hrms_ai.enabled' => true, 'hrms_ai.base_url' => 'http://127.0.0.1:11434']);
        Http::fake(['*' => Http::response([], 503)]);
        $this->expectException(ServiceUnavailableHttpException::class);
        app(LocalOllamaClient::class)->generate('Prompt', []);
    }

    public function test_pdf_extractor_rejects_non_pdf_and_oversized_input(): void
    {
        config(['hrms_ai.max_document_bytes' => 16]);
        $extractor = app(PrivatePdfTextExtractor::class);
        try {
            $extractor->extract('not a PDF');
            $this->fail('Non-PDF input must be rejected.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
        $this->expectException(ValidationException::class);
        $extractor->extract('%PDF-1.4 '.str_repeat('x', 32));
    }

    public function test_tcr_assistance_uses_only_recorded_descriptions_and_never_saves(): void
    {
        config(['hrms_ai.enabled' => true]);
        $scope = $this->createStub(EmployeeScopedAuthorization::class);
        $scope->method('activeEmployeeId')->willReturn(41);
        $scope->method('hasPermission')->willReturnCallback(fn (User $actor, string $permission): bool => $permission === 'tcr.manage.own');

        $evidence = $this->createMock(DailyTcrEvidenceReader::class);
        $evidence->expects($this->once())->method('forEmployeeOnWorkDate')->with(
            $this->isInstanceOf(User::class), 41, '2026-12-04', $this->isInstanceOf(CarbonImmutable::class),
        )->willReturn(['session_summaries' => [[
            'id' => 91, 'completed_work' => 'Reviewed a synthetic leave policy update.',
            'regular_minutes' => 500, 'overtime_minutes' => 30,
        ]], 'task_intervals' => []]);
        $ollama = $this->createMock(LocalOllamaClient::class);
        $ollama->expects($this->once())->method('generate')->with(
            $this->stringContains('Do not add hours'),
            ['work_date' => '2026-12-04', 'recorded_notes' => ['Reviewed a synthetic leave policy update.']],
        )->willReturn(['description' => 'Reviewed the leave policy update.']);

        $assistant = $this->assistant($scope, $ollama, $evidence);
        $result = $assistant->assist(new User, ['feature' => 'tcr_draft', 'work_date' => '2026-12-04']);

        $this->assertSame('Reviewed the leave policy update.', $result['description']);
        $this->assertSame([['type' => 'attendance_session_work_summary', 'id' => 91]], $result['source_references']);
        $this->assertTrue($result['requires_human_review']);
        $this->assertFalse($result['saved']);
        $this->assertArrayNotHasKey('regular_minutes', $result);
    }

    public function test_policy_answer_only_returns_citations_selected_from_verified_sources(): void
    {
        config(['hrms_ai.enabled' => true]);
        $scope = $this->createStub(EmployeeScopedAuthorization::class);
        $scope->method('activeEmployeeId')->willReturn(52);
        $scope->method('hasPermission')->willReturn(false);
        $content = tempnam(sys_get_temp_dir(), 'eev-ai-policy-');
        self::assertIsString($content);
        file_put_contents($content, '%PDF-1.4 synthetic policy bytes');
        try {
            $policyBytes = file_get_contents($content);
            self::assertIsString($policyBytes);
            $policies = $this->createMock(OnboardingPolicyService::class);
            $policies->expects($this->once())->method('current')->with($this->isInstanceOf(User::class), $this->anything())->willReturn(['policies' => [[
                'id' => 17, 'title' => 'Leave policy', 'version' => '2.0', 'policy_type' => 'leave',
                'sha256' => hash('sha256', $policyBytes),
            ]]]);
            $policies->expects($this->once())->method('contentBytes')
                ->with($this->isInstanceOf(User::class), 17, $this->anything())->willReturn($policyBytes);
            $pdf = $this->createMock(PrivatePdfTextExtractor::class);
            $pdf->expects($this->once())->method('extract')->with($policyBytes)->willReturn('Current leave policy excerpt.');
            $ollama = $this->createMock(LocalOllamaClient::class);
            $ollama->expects($this->once())->method('generate')->with(
                $this->stringContains('cite at least one policy'), $this->callback(fn (array $context): bool => $context['question'] === 'How do I request leave?'),
            )->willReturn([
                'answer' => 'Use the leave request process.', 'insufficient_evidence' => false, 'citation_policy_ids' => [17],
            ]);

            $assistant = $this->assistant($scope, $ollama, null, $policies, $pdf);
            $result = $assistant->assist(new User, ['feature' => 'policy_question', 'question' => 'How do I request leave?']);

            $this->assertSame('Use the leave request process.', $result['answer']);
            $this->assertSame([['policy_id' => 17, 'title' => 'Leave policy', 'version' => '2.0', 'policy_type' => 'leave']], $result['citations']);
            $this->assertTrue($result['requires_human_review']);
        } finally {
            @unlink($content);
        }
    }

    public function test_unavailable_task_suggestions_are_still_authorization_gated(): void
    {
        $scope = $this->createStub(EmployeeScopedAuthorization::class);
        $scope->method('activeEmployeeId')->willReturn(null);
        $scope->method('hasPermission')->willReturn(false);

        try {
            $this->assistant($scope)->assist(new User, ['feature' => 'task_assignment_suggestions']);
            $this->fail('An unauthorized workspace must be denied before the unsupported-feature response.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }

    public function test_resume_is_an_allowed_private_employee_document_type(): void
    {
        $this->assertContains('resume', config('employee-documents.types'));
    }

    private function assistant(
        EmployeeScopedAuthorization $scope,
        ?LocalOllamaClient $ollama = null,
        ?DailyTcrEvidenceReader $evidence = null,
        ?OnboardingPolicyService $policies = null,
        ?PrivatePdfTextExtractor $pdf = null,
    ): HrmsAiAssistantService {
        return new HrmsAiAssistantService(
            $scope,
            $ollama ?? $this->createStub(LocalOllamaClient::class),
            $pdf ?? $this->createStub(PrivatePdfTextExtractor::class),
            $evidence ?? $this->createStub(DailyTcrEvidenceReader::class),
            $policies ?? $this->createStub(OnboardingPolicyService::class),
            $this->createStub(EmployeeDocumentService::class),
            $this->createStub(MeetingManagementService::class),
            $this->createStub(ProjectFinanceAuthorization::class),
            $this->createStub(ProjectFinanceService::class),
        );
    }
}
