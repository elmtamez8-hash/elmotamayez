<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * The invitation's link, to the address it names — who may have no account yet, so
 * there is nobody for `DispatchNotification` to address.
 *
 * ⚠️ NOT `ShouldQueue`: a queued copy would store the plain link in the queue, and
 * `invitations` keeps only its hash. HTML by hand, not Markdown: the academy's name
 * is typed by its owner, and escaping leaves a Markdown link in it alive.
 */
final class TeamInvitationMail extends Mailable
{
    public function __construct(
        public readonly string $academy,
        public readonly string $role,
        public readonly string $link,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'دعوة للانضمام إلى فريق «'.$this->academy.'»');
    }

    public function content(): Content
    {
        $link = e($this->link);

        return new Content(htmlString: '<div dir="rtl" style="font-family:Tahoma,Arial,sans-serif;font-size:16px;line-height:1.8">'
            .'<p>مرحباً،</p>'
            .'<p>وصلتك دعوة للانضمام إلى فريق «'.e($this->academy).'» على منصّة المتميز، بدور: '.e($this->role).'.</p>'
            .'<p><a href="'.$link.'" style="display:inline-block;padding:10px 24px;background:#8a1538;color:#ffffff;text-decoration:none;border-radius:8px">افتح الدعوة</a></p>'
            .'<p>ادخل بهذا البريد نفسه لقبولها، أو أنشئ حساباً به. الدعوة صالحة لمدة 7 أيام.</p>'
            .'<p>إن لم يعمل الزر فانسخ هذه الوصلة:<br><span dir="ltr">'.$link.'</span></p>'
            .'<p>إن لم تكن تنتظر هذه الدعوة فتجاهل الرسالة، ولن يحدث شيء.</p></div>');
    }
}
