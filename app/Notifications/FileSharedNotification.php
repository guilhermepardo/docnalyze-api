<?php

namespace App\Notifications;

use App\Entities\File;
use App\Entities\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Emails a user that a file was shared with them, with a link to view it in the web client. The link
 * grants nothing by itself: the viewer pages need the recipient to be signed in (a signed-out
 * recipient is sent to sign in first, then back to the file), and the API checks the share.
 */
class FileSharedNotification extends Notification
{
    /** The web client's viewer page for each file extension; anything else opens in the PDF viewer. */
    private const array VIEWER_PATHS = [
        'doc' => 'document',
        'docx' => 'document',
        'xls' => 'spreadsheet',
        'xlsx' => 'spreadsheet',
    ];

    public function __construct(
        public readonly File $file,
        public readonly User $owner,
    ) {}

    /**
     * @return list<string>
     */
    public function via(User $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        $ownerName = trim($this->owner->getFirstName().' '.$this->owner->getLastName());
        $fileName = $this->file->getFilenameWithExtension();

        return (new MailMessage)
            ->subject("{$ownerName} shared \"{$fileName}\" with you")
            ->greeting("Hello {$notifiable->getFirstName()},")
            ->line("{$ownerName} ({$this->owner->getEmail()}) shared \"{$fileName}\" with you on ".config('app.name').'.')
            ->action('View file', $this->viewUrl())
            ->line('You will be asked to sign in if you are not already. The file also appears in your Recent files.');
    }

    /**
     * The file's viewer page in the web client, e.g. `https://app.example.com/documents/{id}/document?name=contract.docx`.
     * The name is what the page shows as its title before the file loads.
     */
    public function viewUrl(): string
    {
        $viewer = self::VIEWER_PATHS[$this->file->getExtension() ?? ''] ?? 'view';

        return rtrim((string) config('app.frontend_url'), '/')
            .'/documents/'.rawurlencode($this->file->getId()).'/'.$viewer
            .'?'.http_build_query(['name' => $this->file->getOriginalFilename()]);
    }
}
