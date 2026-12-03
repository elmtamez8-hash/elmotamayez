<?php

declare(strict_types=1);

/*
| أحدَ عشرَ مفتاحاً غائباً عن ترجمةِ الحزمة.
|
| ⚠️ اثنانِ منها **زرّان مرئيّان** على كلِّ حقلِ رفعِ ملفّ («تنزيل» و«فتح في
| تبويب جديد»)، وكانا يظهرانِ بالإنجليزيّةِ في نموذجٍ عربيٍّ بالكامل. والبقيّةُ
| نصوصٌ يقرؤها قارئُ الشاشة: شريطُ أدواتِ المحرِّر، وأعمدةُ الجداولِ المتكرّرة،
| وإعلانُ إضافةِ وسمٍ أو حذفِه.
|
| ملفٌّ جزئيّ: ما لا يُذكَرُ هنا يبقى على ترجمتِه الأصليّة.
*/

return array_replace_recursive([

    // أضافَتها الحزمةُ في 5.9.0.
    'builder' => [
        'block_picker' => [
            'no_search_results_message' => 'لا توجد كتل مطابقة لبحثك.',
            'search_prompt' => 'ابحث في الكتل',
        ],
    ],

    'color_picker' => [
        'panel_label' => 'مُنتقي الألوان',
    ],

    /*
    | حقولُ مُنتقي التاريخِ الخمسة، وكلُّها `aria-label` لا يقرؤها إلّا قارئُ
    | الشاشة — فلا تظهرُ في لقطةِ شاشةٍ ولا في مسحٍ للـDOM المرئيّ، وهي عائلةُ
    | السبعةِ والثلاثينَ التي فتحَ هذا الملفُّ لأجلِها. أضافَتها الحزمةُ في 5.7.6،
    | و`rich_editor.toolbar.label` معها إلى جانبِ `aria_label` القديمِ أدناه.
    */
    'date_time_picker' => [

        'month_select' => [
            'label' => 'الشهر',
        ],

        'year_input' => [
            'label' => 'السنة',
        ],

        'hour_input' => [
            'label' => 'الساعة',
        ],

        'minute_input' => [
            'label' => 'الدقيقة',
        ],

        'second_input' => [
            'label' => 'الثانية',
        ],

    ],

    'file_upload' => [

        'actions' => [

            'download' => [
                'label' => 'تنزيل',
            ],

            'open' => [
                'label' => 'فتح في تبويب جديد',
            ],

        ],

        'editor' => [
            'label' => 'محرِّر الصورة',
        ],

    ],

    'key_value' => [

        'columns' => [

            'actions' => [
                'label' => 'إجراءات',
            ],

            'reorder' => [
                'label' => 'إعادة الترتيب',
            ],

        ],

    ],

    'repeater' => [

        'columns' => [

            'actions' => [
                'label' => 'إجراءات',
            ],

            'reorder' => [
                'label' => 'إعادة الترتيب',
            ],

        ],

    ],

    'rich_editor' => [

        'toolbar' => [
            // المفتاحانِ معاً عمداً: `aria_label` تهجئةُ ما قبلَ 5.7.6 و`label`
            // تهجئتُها. حذفُ القديمِ يتركُ نصّاً إنجليزيّاً على أيِّ نشرةٍ لم
            // تُرقَّ بعد، وهو ما لا يقولُه شيء.
            'aria_label' => 'شريط أدوات المحرِّر',
            'label' => 'شريط أدوات المحرِّر',
        ],

        'actions' => [
            'close_panel' => [
                'label' => 'إغلاق اللوحة',
            ],
        ],

        'custom_blocks' => [
            'actions' => [
                'delete' => [
                    'label' => 'حذف الكتلة',
                ],
                'edit' => [
                    'label' => 'تعديل الكتلة',
                ],
            ],
            'no_search_results_message' => 'لا توجد كتل مطابقة لبحثك.',
            'search_label' => 'البحث في الكتل',
            'search_prompt' => 'ابحث في الكتل',
        ],

    ],

    // أضافَتها الحزمةُ في 5.9.0.
    'select' => [
        'actions' => [
            'clear' => [
                'label' => 'مسح الاختيار',
            ],
            'remove_option' => [
                'label' => 'إزالة :label',
            ],
        ],
        'search_label' => 'بحث',
    ],

    'tags_input' => [
        'tag_added' => 'أُضيف الوسم :tag',
        'tag_removed' => 'حُذف الوسم :tag',
    ],

], /*
| Keys Filament 5.12 added (2026-12-03) with no Arabic of its own — a missing
| key falls back to English silently, and PanelVendorArabicTest fails on it.
*/
[
  'builder' => [
    'reordering' => [
      'item' => 'كتلة',
      'position' => ':label، الموضع :position من :count',
      'moved' => 'نُقل :label إلى الموضع :position من :count',
    ],
  ],
  'file_upload' => [
    'placeholder' => 'لم تُرفع أيّ ملفات',
  ],
  'key_value' => [
    'actions' => [
      'move_down' => [
        'label' => 'تحريك لأسفل',
      ],
      'move_up' => [
        'label' => 'تحريك لأعلى',
      ],
    ],
    'reordering' => [
      'row' => 'صفّ',
      'position' => ':label، الموضع :position من :count',
      'moved' => 'نُقل :label إلى الموضع :position من :count',
    ],
  ],
  'repeater' => [
    'reordering' => [
      'item' => 'عنصر',
      'position' => ':label، الموضع :position من :count',
      'moved' => 'نُقل :label إلى الموضع :position من :count',
    ],
  ],
  'select' => [
    'error_message' => 'تعذّر تحميل الخيارات. حاول مرة أخرى.',
    'required_description' => 'اختر خياراً.',
  ],
]);
