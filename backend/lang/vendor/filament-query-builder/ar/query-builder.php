<?php

declare(strict_types=1);

/*
| مفتاحان غائبانِ عن ترجمةِ الحزمة: اسمُ مجموعةِ الشروطِ لقارئِ الشاشة، والتلميحُ
| الذي يظهرُ عندَ بلوغِ سقفِ الشروط. ملفٌّ جزئيّ.
*/

return array_replace_recursive([

    'form' => [

        'or_groups' => [
            'group' => [
                'label' => 'مجموعات',
            ],
        ],

    ],

    'max_rules_reached_tooltip' => 'بلغتَ الحدَّ الأقصى وهو :count شرطاً.',

], /*
| Keys Filament 5.12 added (2026-12-03) with no Arabic of its own — a missing
| key falls back to English silently, and PanelVendorArabicTest fails on it.
*/
[
  'form' => [
    'or_groups' => [
      'block' => [
        'picker_group' => 'المنطق',
      ],
    ],
  ],
]);
