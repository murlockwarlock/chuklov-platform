<?php

namespace App\Modules\Sessions\Application;

use App\Models\User;
use App\Modules\Identity\Domain\Models\Client;
use App\Modules\MedicalProfiles\Domain\Contracts\MedicalKeyResolverInterface;
use App\Modules\Security\Application\RecordAuditEvent;
use App\Modules\Sessions\Application\DTOs\MedicalSessionTestData;
use App\Modules\Sessions\Application\DTOs\UpdateMedicalSessionTestCommand;
use App\Modules\Sessions\Domain\Models\MedicalSession;
use App\Modules\Sessions\Domain\Models\MedicalTestDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class UpdateMedicalSessionTest
{
    public function __construct(
        private MedicalSessionAuthorization $authorization,
        private MedicalKeyResolverInterface $keyResolver,
        private MedicalSessionTestWriter $testWriter,
        private MedicalSessionTestReader $testReader,
        private MedicalSessionSnapshotHasher $snapshotHasher,
        private MedicalTest18SafetyMarker $test18SafetyMarker,
        private RecordAuditEvent $audit,
        private GetSession $getSession,
    ) {}

    public function handle(
        User $actor,
        MedicalSession $session,
        UpdateMedicalSessionTestCommand $command,
        ?Client $expectedClient = null,
    ): ?MedicalSessionTestData {
        $organization = $this->authorization->authorizeManageSession($actor, $session, $expectedClient);
        $organizationId = (int) $organization->getKey();

        if ($command->testId < 1 || (int) ($command->test['test_id'] ?? 0) !== $command->testId) {
            throw ValidationException::withMessages([
                'test_results' => 'Выбранный тест недоступен.',
            ]);
        }

        $result = DB::transaction(function () use ($actor, $command, $organization, $organizationId, $session): ?MedicalSessionTestData {
            /** @var MedicalSession|null $existing */
            $existing = MedicalSession::query()
                ->where('organization_id', $organizationId)
                ->whereKey($session->getKey())
                ->lockForUpdate()
                ->first();

            if ($existing === null) {
                throw ValidationException::withMessages([
                    'session' => 'Медицинский сеанс не найден в текущей организации.',
                ]);
            }

            if ($command->expectedSnapshot !== null
                && ! hash_equals($command->expectedSnapshot, $this->snapshotHasher->forTest($existing, $command->testId))) {
                throw ValidationException::withMessages([
                    'test_results' => 'Тест изменился в другой вкладке. Введённые значения остались в форме. Проверьте актуальные данные и повторите сохранение.',
                ]);
            }

            $keyVersion = $this->keyResolver->getCurrentKeyVersion($organizationId);
            $changed = $this->testWriter->replaceOne($existing, $command->test, $keyVersion);
            if ($changed && $existing->status->value === 'completed') {
                $existing->edited_at = now();
                $existing->save();
            }
            $this->syncTest18SafetyMarker($actor, $existing, $command->test);

            $this->audit->handle(
                organization: $organization,
                actor: $actor,
                action: 'medical.session.test_updated',
                targetType: MedicalSession::class,
                targetId: (string) $existing->getKey(),
                metadata: [
                    'source' => 'crm',
                    'test_id' => $command->testId,
                    'key_version' => $keyVersion,
                ],
            );

            return $this->testReader->test($existing, $command->testId);
        });

        $this->getSession->invalidate($actor->getKey(), $organizationId, $session->getKey());

        return $result;
    }

    /** @param array<string, mixed> $test */
    private function syncTest18SafetyMarker(User $actor, MedicalSession $session, array $test): void
    {
        $definitionId = MedicalTestDefinition::query()
            ->where('organization_id', $session->organization_id)
            ->where('key', 'medical_test_018')
            ->value('id');
        if ($definitionId === null || (int) ($test['test_id'] ?? 0) !== (int) $definitionId) {
            return;
        }

        $structured = $test['structured'] ?? $test['structured_payload'] ?? null;
        if (is_array($structured)) {
            $this->test18SafetyMarker->handleFromResult($actor, $session, $structured);
        }
    }
}
