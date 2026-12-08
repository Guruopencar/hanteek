<?php

namespace App\Http\Resources;

use App\Models\Contract;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OfferInformationResource extends JsonResource
{
    public function __construct(Contract $contract, private readonly string $tab)
    {
        parent::__construct($contract);
    }

    public function toArray(Request $request): array
    {
        $english = $request->getPreferredLanguage(['uk', 'en']) === 'en';
        $label = fn (string $uk, string $en) => $english ? $en : $uk;
        $rows = [];
        $field = static function (int $id, string $label, mixed $value) use (&$rows): void {
            if ($value !== null && $value !== '') {
                $rows[] = ['id' => $id, 'type' => 'field', 'label' => $label, 'value' => (string) $value];
            }
        };

        switch ($this->tab) {
            case 'agreement':
                $title = $label('Умови контракту', 'Agreement');
                $field(1, $label('Назва', 'Title'), $this->title);
                $field(2, $label('Опис', 'Description'), $this->description);
                $hourly = $this->contract_type === 'time_material';
                $field(3, $label('Тип оплати', 'Payment type'), $hourly
                    ? $label('Погодинна', 'Hourly') : $label('Фіксована', 'Fixed price'));
                $price = $hourly ? $this->hourly_rate : $this->total_amount;
                $field(4, $hourly ? $label('Ставка за годину', 'Hourly rate') : $label('Сума', 'Amount'),
                    $price === null ? null : $price . ' ' . $this->currency);
                $field(5, $label('Оцінка в годинах', 'Estimated hours'), $this->estimated_hours);
                $field(6, $label('Термін', 'Deadline'), $this->deadline_at?->toDateString());
                break;
            case 'vacancy':
                $title = $label('Вакансія', 'Vacancy');
                $vacancy = $this->vacancy;
                if ($vacancy && $vacancy->owner_id === $this->owner_id && $vacancy->project_id === $this->resource->projectForRead()?->id) {
                    $field(1, $label('Назва', 'Title'), $vacancy->title);
                    $field(2, $label('Опис', 'Description'), $vacancy->description);
                    $field(3, $label('Вимоги', 'Requirements'), $vacancy->requirements);
                    $field(4, $label('Розташування', 'Location'), $vacancy->location);
                }
                break;
            case 'resume':
                $title = $label('Резюме', 'Résumé');
                $resume = $this->developer->developerResume;
                if ($resume?->is_published) {
                    $field(1, $label('Посада', 'Position'), $resume->position);
                    $field(2, $label('Опис', 'Description'), $resume->description);
                    $field(3, $label('Досвід у роках', 'Years of experience'), $resume->experience_years);
                    $field(4, $label('Навички', 'Skills'), implode(', ', $resume->skills ?? []));
                }
                break;
            case 'documentation':
                $title = $label('Документація', 'Documentation');
                if (filter_var($this->document_url, FILTER_VALIDATE_URL)
                    && in_array(parse_url($this->document_url, PHP_URL_SCHEME), ['http', 'https'], true)) {
                    $rows[] = ['id' => 1, 'type' => 'file', 'title' => $this->title, 'url' => $this->document_url];
                }
                break;
        }

        $owner = $request->user()->id === $this->owner_id;
        $pending = $this->status === 'pending_signature';
        $developerCanDecide = $pending && !$owner && $this->isSignedByOwner() && !$this->isSignedByDeveloper()
            && $this->resource->linkedProjects()->count() === 1;
        if ($this->tab === 'agreement' && $owner && $pending && !$this->isSignedByOwner() && !$this->isSignedByDeveloper()) {
            $rows[] = ['id' => 7, 'type' => 'button', 'title' => $label('Редагувати', 'Edit')];
        }
        return [
            'sections' => $rows ? [['id' => 1, 'title' => $title, 'rows' => $rows]] : [],
            'can_accept' => $owner ? $pending && !$this->isSignedByOwner() : $developerCanDecide,
            'can_decline' => $owner ? $pending : $developerCanDecide,
        ];
    }
}
