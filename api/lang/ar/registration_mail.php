<?php

return [
    'greeting' => 'مرحبًا :name،',
    'reference' => 'رقم تسجيلك: :reference',
    'refund' => 'جارٍ رد مبلغ :amount :currency. تستغرق البنوك عادةً من 5 إلى 10 أيام عمل.',
    'action' => 'عرض التسجيل',
    'subject' => [
        'pending_approval' => 'استلمنا تسجيلك في :event',
        'awaiting_payment' => 'أكمل الدفع لتأكيد تسجيلك في :event',
        'confirmed' => 'تم تأكيد تسجيلك في :event',
        'rejected' => 'بخصوص تسجيلك في :event',
        'expired' => 'انتهت مدة حجزك في :event',
        'cancelled' => 'تم إلغاء تسجيلك في :event',
    ],
    'body' => [
        'pending_approval' => 'تسجيلك (:ticket) في :event في انتظار موافقة المنظم. سنراسلك عند مراجعته.',
        'awaiting_payment' => 'مكانك (:ticket) في :event محجوز حتى :expires. أكمل الدفع قبل ذلك لتأكيده.',
        'confirmed' => 'تم تأكيد تسجيلك (:ticket) في :event.',
        'rejected' => 'لم يتمكن المنظم من قبول تسجيلك (:ticket) في :event. السبب: :reason',
        'expired' => 'لم يكتمل الدفع لتسجيلك (:ticket) في :event في الوقت المحدد، فتم إتاحة المكان لغيرك.',
        'cancelled' => 'تم إلغاء تسجيلك (:ticket) في :event.',
    ],
];
