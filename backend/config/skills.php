<?php

/*
 * Skill taxonomy and how it is read from the firm's own matters.
 * Edit here, then run: php artisan skills:sync. Existing people keep their saved skills.
 *
 * 'keywords' on technology domains are matched against a matter's free-text technology field
 * to file it under a domain. 'service_codes' say which project service codes count as that kind of work.
 * Service-code groupings are a first reading of the firm's codes; please review them.
 */
return [
    'domains' => [
        'electronics' => ['Electronics and semiconductors', ['electronic', 'semiconductor', 'circuit', 'sensor', 'iot', 'embedded', 'display', 'battery']],
        'software' => ['Software, AI and data', ['software', 'algorithm', 'machine learning', 'artificial intelligence', 'neural', 'blockchain', 'cloud computing', 'computer-implemented', 'big data', 'cybersecurity']],
        'telecom' => ['Telecom and networks', ['telecom', 'wireless', '5g', '4g', 'network', 'antenna', 'signal processing', 'communication']],
        'mechanical' => ['Mechanical and manufacturing', ['mechanical', 'machine', 'gear', 'pump', 'valve', 'engine', 'manufacturing', 'robot']],
        'automotive' => ['Automotive and EV', ['automotive', 'vehicle', 'electric vehicle', 'powertrain', 'transmission']],
        'chemical' => ['Chemical and materials', ['chemical', 'polymer', 'material', 'coating', 'catalyst', 'composite', 'nano']],
        'pharma_bio' => ['Pharma and biotech', ['pharma', 'drug', 'biotech', 'biolog', 'formulation', 'therapeutic', 'vaccine', 'genetic', 'peptide']],
        'medical' => ['Medical devices', ['medical', 'surgical', 'diagnostic', 'implant', 'wearable', 'healthcare']],
        'energy' => ['Energy and environment', ['energy', 'solar', 'wind', 'hydrogen', 'fuel cell', 'waste water', 'renewable']],
        'agri_food' => ['Agriculture and food', ['agri', 'crop', 'food', 'beverage', 'seed', 'farm']],
    ],

    'offices' => [
        'IN' => 'Indian Patent Office', 'US' => 'USPTO', 'EP' => 'European Patent Office', 'WO' => 'WIPO / PCT',
        'JP' => 'Japan Patent Office', 'CN' => 'China (CNIPA)', 'GB' => 'UK IPO', 'KR' => 'Korea (KIPO)',
    ],

    'services' => [
        'drafting' => ['Drafting specifications and claims', ['PRV', 'CPT', 'CPD', 'CVP', 'CPE', 'PCT']],
        'filing' => ['Filing and national phase', ['NAP', 'NPE', 'NAF', 'NPA', 'DVA', 'PAD', '18F', '18A', '9EP', '98A', '27F', '24F']],
        'examination' => ['Examination report responses', ['FER', 'SER', 'TER', 'ROA']],
        'hearing' => ['Hearings', ['HRG', 'ERH']],
        'opposition' => ['Oppositions', ['OPP', 'PGO']],
        'renewals' => ['Renewals and maintenance', ['REN', 'RNF', 'GRT']],
    ],

    'languages' => ['en' => 'English', 'hi' => 'Hindi', 'ta' => 'Tamil', 'te' => 'Telugu', 'de' => 'German', 'fr' => 'French', 'ja' => 'Japanese', 'zh' => 'Chinese'],

    // Level 1 (aware) to 4 (expert) suggested from the number of matters someone has handled for a skill.
    'derived_levels' => [1 => 1, 3 => 2, 10 => 3, 25 => 4],
];
