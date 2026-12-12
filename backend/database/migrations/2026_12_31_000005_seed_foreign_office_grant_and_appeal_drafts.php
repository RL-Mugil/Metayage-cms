<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Grant (GRT), appeal (APL) and appeal-response (APR) workflows for the foreign offices, stored as DRAFTS like
 * 2026_12_31_000004: a second super admin or partner approves each in Settings -> Rules & Workflows. A draft changes nothing
 * until approved. Periods appear in a stage name only where confirmed from official guidance (CIPO: final fee within
 * 4 months of the notice of allowance; CNIPA: reexamination request within 3 months of receiving a rejection decision).
 */
return new class extends Migration
{
    private const VERSION = 'LIB-2';

    private function s(string $name, ?string $status = 'In Progress', ?array $events = null): array
    {
        return [$name, $status, $events];
    }

    /** @return array<int, array{0:string,1:string,2:string,3:array}> [office, service, name, stages] */
    private function library(): array
    {
        // office => [office name, grant steps between "allowance received" and "granted"]
        $grant = [
            'AU' => ['IP Australia', [$this->s('Acceptance advertised, 3-month opposition period monitored', 'In Progress', ['acceptance_received']), $this->s('Patent sealed', 'In Progress', ['grant_fee_paid'])]],
            'CA' => ['CIPO', [$this->s('Notice of allowance received, final fee deadline docketed (4 months from the notice)', 'In Progress', ['acceptance_received']), $this->s('Client approval of the final fee'), $this->s('Final fee paid', 'In Progress', ['grant_fee_paid'])]],
            'ZA' => ['CIPC', [$this->s('Acceptance of the application', 'In Progress', ['acceptance_received']), $this->s('Grant published', 'In Progress', ['grant_fee_paid'])]],
            'SG' => ['IPOS', [$this->s('Notice of eventual grant received', 'In Progress', ['acceptance_received']), $this->s('Client approval of the grant fee'), $this->s('Grant fee paid', 'In Progress', ['grant_fee_paid'])]],
            'GB' => ['UKIPO', [$this->s('Notice of grant received', 'In Progress', ['acceptance_received']), $this->s('Grant published', 'In Progress', ['grant_fee_paid'])]],
            'HK' => ['HKIPD', [$this->s('Request for registration and grant filed', 'In Progress', ['grant_fee_paid'])]],
            'ES' => ['OEPM', [$this->s('Grant decision received', 'In Progress', ['acceptance_received']), $this->s('Grant fees paid and publication monitored', 'In Progress', ['grant_fee_paid'])]],
            'CN' => ['CNIPA', [$this->s('Notice of grant and registration formalities received', 'In Progress', ['acceptance_received']), $this->s('Client approval of the registration fee'), $this->s('Registration fee and first annual fee paid', 'In Progress', ['grant_fee_paid'])]],
            'DE' => ['DPMA', [$this->s('Grant decision received', 'In Progress', ['acceptance_received']), $this->s('Grant published, opposition period monitored', 'In Progress', ['grant_fee_paid'])]],
            'KR' => ['KIPO', [$this->s('Notice of allowance received', 'In Progress', ['acceptance_received']), $this->s('Client approval of the registration fee'), $this->s('Registration fee paid', 'In Progress', ['grant_fee_paid'])]],
            'JP' => ['JPO', [$this->s('Decision to grant received', 'In Progress', ['acceptance_received']), $this->s('Client approval of the first-year fees'), $this->s('First-year fees paid', 'In Progress', ['grant_fee_paid'])]],
        ];

        $appeal = [
            'AU' => 'Federal Court of Australia (appeal from the decision of the Commissioner\'s delegate)',
            'CA' => 'Federal Court of Canada',
            'SG' => 'IPOS Registrar, then the High Court',
            'GB' => 'Patents Court',
            'CN' => 'CNIPA reexamination, then the Beijing IP Court',
            'DE' => 'Federal Patent Court (BPatG)',
            'KR' => 'IP Trial and Appeal Board (IPTAB), then the Patent Court',
            'JP' => 'JPO appeal trial, then the IP High Court',
            'ES' => 'OEPM appeal, then the courts',
        ];

        $out = [];
        foreach ($grant as $code => [$office, $steps]) {
            $stages = [$this->s("Allowance or grant notice from {$office} expected, instructions confirmed", 'Open')];
            foreach ($steps as $step) {
                $stages[] = $step;
            }
            $stages[] = $this->s('Patent granted, certificate recorded', 'Granted', ['granted']);
            $stages[] = $this->s('Certificate and grant details sent to the client');
            $stages[] = $this->s('Annual fee schedule set (renewal service takes over)', 'Completed');
            $out[] = [$code, 'GRT', "{$code} grant ({$office})", $stages];
        }

        foreach ($appeal as $code => $body) {
            $reexam = $code === 'CN' ? ' (reexamination request within 3 months of receiving the rejection decision)' : '';
            $out[] = [$code, 'APL', "{$code} appeal ({$body})", [
                $this->s("Refusal / decision received and appeal deadline docketed{$reexam}", 'Open', ['refused']),
                $this->s('Grounds analysed and options advised to the client'),
                $this->s("Client instructions and fee authority for the appeal ({$body})"),
                $this->s('Appeal / request and grounds drafted'),
                $this->s('Internal review'),
                $this->s('Client approval'),
                $this->s('Appeal filed, fees paid', 'In Progress', ['appeal_filed']),
                $this->s('Further submissions and evidence filed', 'In Progress', ['response_filed']),
                $this->s('Hearing date set'),
                $this->s('Hearing attended', 'In Progress', ['hearing_held']),
                $this->s('Decision awaited', 'On Hold'),
                $this->s('Decision received and client advised', 'Completed', ['granted', 'refused']),
            ]];
            $out[] = [$code, 'APR', "{$code} appeal response ({$body})", [
                $this->s('Appeal papers received and response deadline docketed', 'Open', ['appeal_filed']),
                $this->s('Grounds of appeal analysed'),
                $this->s('Response strategy agreed with the client'),
                $this->s('Response and evidence drafted'),
                $this->s('Internal review'),
                $this->s('Client approval'),
                $this->s('Response filed', 'In Progress', ['response_filed']),
                $this->s('Hearing attended', 'In Progress', ['hearing_held']),
                $this->s('Decision awaited', 'On Hold'),
                $this->s('Decision received and client advised', 'Completed', ['granted', 'refused']),
            ]];
        }

        return $out;
    }

    public function up(): void
    {
        foreach ($this->library() as [$office, $service, $name, $stages]) {
            if (DB::table('jurisdiction_lifecycle_templates')->where(['jurisdiction' => $office, 'service_code' => $service, 'version' => self::VERSION])->exists()) {
                continue;
            }
            $id = DB::table('jurisdiction_lifecycle_templates')->insertGetId([
                'jurisdiction' => $office, 'service_code' => $service, 'name' => $name, 'version' => self::VERSION,
                'effective_from' => '2026-12-05', 'is_active' => false,
                'notes' => 'Draft. Review, then approve (a second person) to replace the "Other offices" workflow for new cases.',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach (array_values($stages) as $i => [$stage, $status, $events]) {
                DB::table('jurisdiction_lifecycle_stages')->insert([
                    'jurisdiction_lifecycle_template_id' => $id,
                    'stage_code' => 'S'.str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT),
                    'stage_name' => $stage, 'sequence_order' => $i, 'target_duration_days' => 15,
                    'gate_criteria' => json_encode(array_filter(['project_status' => $status, 'advances_on_event_types' => $events ?: null])),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        $ids = DB::table('jurisdiction_lifecycle_templates')->where(['version' => self::VERSION, 'is_active' => false])->pluck('id');
        DB::table('jurisdiction_lifecycle_stages')->whereIn('jurisdiction_lifecycle_template_id', $ids)->delete();
        DB::table('jurisdiction_lifecycle_templates')->whereIn('id', $ids)->delete();
    }
};
