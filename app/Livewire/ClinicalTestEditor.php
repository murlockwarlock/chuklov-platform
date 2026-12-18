<?php

namespace App\Livewire;

use App\Filament\Resources\Clients\Resources\Sessions\Schemas\ClinicalTestProtocol;
use App\Models\User;
use App\Modules\Organizations\Application\OrganizationContext;
use App\Modules\Sessions\Application\MedicalClinicalCatalog;
use App\Modules\Sessions\Application\MedicalSessionAuthorization;
use App\Modules\Sessions\Domain\Models\MedicalSession;
use App\Modules\Sessions\Domain\Models\MedicalTestDefinition;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Concerns\RestrictsFileUploadsToSchemaComponents;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

final class ClinicalTestEditor extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use RestrictsFileUploadsToSchemaComponents;

    #[Locked]
    public int $sessionId = 0;

    #[Locked]
    public int $testId = 0;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public function mount(int $sessionId, int $testId): void
    {
        $this->sessionId = $sessionId;
        $this->testId = $testId;
        $this->authorizeEditor();
        $this->form->fill($this->editorState());
    }

    public function form(Schema $schema): Schema
    {
        $test = $this->definition();
        abort_unless($test instanceof MedicalTestDefinition, 404);

        return $schema
            ->components(ClinicalTestProtocol::editorSchemaFor($test))
            ->statePath('data')
            ->operation('edit');
    }

    public function save(): void
    {
        $this->authorizeEditor();
        $validated = $this->form->getState();
        $raw = $this->form->getRawState();

        $this->dispatch(
            'clinical-test-editor-save',
            sessionId: $this->sessionId,
            testId: $this->testId,
            data: $validated,
            rawData: is_array($raw) ? $raw : [],
        );
    }

    public function render(): View
    {
        return view('livewire.clinical-test-editor');
    }

    /** @return array<string, mixed> */
    private function editorState(): array
    {
        return ClinicalTestProtocol::editorStateFor(
            $this->actor(),
            $this->session(),
            $this->session()->client,
            $this->testId,
        );
    }

    private function authorizeEditor(): void
    {
        $session = $this->session();
        app(MedicalSessionAuthorization::class)->authorizeManageSession(
            $this->actor(),
            $session,
            $session->client,
        );
    }

    private function actor(): User
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User, 403);

        return $actor;
    }

    private function session(): MedicalSession
    {
        return MedicalSession::query()
            ->where('organization_id', app(OrganizationContext::class)->id())
            ->whereKey($this->sessionId)
            ->firstOrFail();
    }

    private function definition(): ?MedicalTestDefinition
    {
        if ($this->testId < 1) {
            return null;
        }

        return app(MedicalClinicalCatalog::class)->testDefinition(
            app(OrganizationContext::class)->id(),
            $this->testId,
        );
    }
}
