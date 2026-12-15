<?php

namespace App\Services;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class KarkloofIndemnity
{
    public const VERSION = 'karkloof-v2';

    public const LEGAL_GUARDIAN = 'legal_guardian';

    public const GUARDIAN_PERMISSION = 'guardian_permission';

    public static function declarations(array $input, bool $minor, ?string $signerName): array
    {
        $rules = [
            'photo_video_consent' => 'required|in:yes,no',
        ];

        if ($minor) {
            $rules += [
                'signer_authority' => 'required|in:legal_guardian,guardian_permission',
                'guardian_contact_name' => 'exclude_unless:signer_authority,guardian_permission|required_without:school_consent_reference|nullable|string|max:191',
                'guardian_contact_phone' => 'exclude_unless:signer_authority,guardian_permission|required_without:school_consent_reference|required_with:guardian_contact_name|nullable|string|max:40',
                'school_consent_reference' => 'exclude_unless:signer_authority,guardian_permission|nullable|string|max:191',
            ];
        }

        $validated = Validator::make($input, $rules, [
            'photo_video_consent.required' => 'Choose Yes or No for photo and video consent.',
        ])->validate();

        if ($minor && blank($signerName)) {
            throw ValidationException::withMessages(['guardian_name' => 'Enter the full name of the adult signing for this child.']);
        }

        $schoolReference = $validated['school_consent_reference'] ?? null;

        return [
            'signer_name' => $signerName,
            'signer_authority' => $validated['signer_authority'] ?? null,
            'guardian_contact_name' => $schoolReference ? null : ($validated['guardian_contact_name'] ?? null),
            'guardian_contact_phone' => $schoolReference ? null : ($validated['guardian_contact_phone'] ?? null),
            'school_consent_reference' => $schoolReference,
            'photo_video_consent' => $validated['photo_video_consent'],
        ];
    }

    public static function document(bool $karkloofWording = true): array
    {
        return [
            'version' => $karkloofWording ? self::VERSION : 'canopy-v2',
            'title' => $karkloofWording ? 'Karkloof Canopy Tour - Indemnity Disclaimer and Waiver' : 'Canopy Tours - Indemnity Disclaimer and Waiver',
            'notice' => [
                'title' => 'Important Risk and Liability Notice',
                'text' => 'The Canopy Tour involves height and speed. A fall, collision or other incident can cause serious injury or death. This form asks you to accept specified risks, limits certain claims and may require you to reimburse or indemnify Canopy Tours. Read it before agreeing to take part and ask staff to explain anything you do not understand.',
            ],
            'sections' => [
                [
                    'heading' => '1. Who and what this form covers',
                    'paragraphs' => [
                        $karkloofWording
                            ? '"Canopy Tours" means Karkloof Canopy (Pty) Ltd t/a Karkloof Canopy Tours, Tree Top Tours (Pty) Ltd, Karkloof Tree Living (Pty) Ltd, Moyana Leisure (Pty) Ltd, Rockwood Leisure (Pty) Ltd, the Thomas Hancock Family Trust or Nicholas Hancock as owners of properties used for the activity, and Mpathana Farm Property CC. It includes their respective holding companies, subsidiaries, affiliates, employees, directors, members, agents, shareholders and representatives involved in the activity.'
                            : '"Canopy Tours" means the operating company, site operator, land or property owners, and their respective holding companies, subsidiaries, affiliates, employees, directors, members, agents, shareholders, contractors and representatives involved in the activity.',
                        '"Activity" includes the canopy tour and related activities, including the safety briefing, equipment fitting, ziplines, platforms, bridges, paths, walking and hiking, team-building games and activities, any guided abseil, and vehicle transport offered or arranged by Canopy Tours, including through an engaged third party.',
                        '"Participant" means the person named in the signing section. An adult signing for a participant under 18 confirms their authority under clause 2.5 and gives the acknowledgements and undertakings in this form on the child\'s behalf.',
                    ],
                ],
                [
                    'heading' => '2. Risk acknowledgement and participant obligations',
                    'paragraphs' => [
                        '2.1 I understand and accept the inherent risks of the activity. These include falls from height, collisions at speed, slips and trips, vehicle incidents, falling rocks, branches or trees, wind and other weather hazards, encounters with animals, reptiles or insects, and exposure to communicable illness. These risks may result in serious injury, illness or death.',
                        '2.2 I agree to attend the safety briefing before taking part and to follow all guide instructions, including those on equipment, movement on platforms, riding position, braking where instructed and safe arrival.',
                        '2.3 If I am taking part, I confirm that I am in good health and am not pregnant or under the influence of alcohol or narcotics. If I am signing for a child, I confirm the same for the child to the best of my knowledge. In either case, I will tell the guides before the activity about any condition, injury or other circumstance that could affect safe participation.',
                        '2.4 I will act responsibly at all times. I will not smoke or light any flame while wearing ziplining equipment or from departure from reception until return.',
                        '2.5 If I sign for a child, I confirm that I am the child\'s legal guardian with authority to sign, or that I have obtained express permission from the child\'s legal guardian both for the child to take part in this activity and for me to sign this indemnity on the child\'s behalf.',
                    ],
                ],
                [
                    'heading' => '3. Waiver and indemnity',
                    'paragraphs' => [
                        'I waive all claims against Canopy Tours for harm, injury, illness, death or loss, including loss of or damage to property or personal effects, arising while taking part in or in connection with the activity, including claims arising from an act or omission including negligence by Canopy Tours or anyone acting on its behalf. I agree to indemnify Canopy Tours for third-party claims arising from or in connection with the activity, including reasonable legal costs attributable to defending those claims.',
                    ],
                ],
                [
                    'heading' => '4. Emergency treatment and participation decisions',
                    'paragraphs' => [
                        'In the event of an emergency Canopy Tours may, at its discretion and without admission of liability, arrange emergency medical treatment, transport or hospitalisation for the participant. I will reimburse reasonable costs actually paid by Canopy Tours on the participant\'s behalf. This clause does not affect any duty of care or liability imposed by law.',
                        'Canopy Tours may refuse, suspend or stop participation for safety, health, weather, equipment or conduct reasons. Any refund is handled under the applicable booking terms and South African law.',
                    ],
                ],
                [
                    'heading' => '5. Governing law',
                    'paragraphs' => [
                        'South African law governs this form. The South African courts have jurisdiction, subject to any statutory dispute-resolution rights. The form binds the signer\'s estate and legal representatives.',
                    ],
                ],
                [
                    'heading' => '6. Optional photo and video consent',
                    'paragraphs' => [
                        'I may choose whether I consent to Canopy Tours using identifiable photos or videos of the participant for its marketing, promotions and social media. My choice does not affect participation.',
                    ],
                ],
            ],
            'acceptance' => 'I have read this form and had the opportunity to ask questions. By signing below, I expressly acknowledge the risks in clause 2.1 and agree to the waiver and indemnity in clause 3.',
        ];
    }
}
