<?php

namespace App\Mail;

use App\Models\BookingRequest;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class BookingPriorityEventUpdate extends Mailable
{
    use Queueable, SerializesModels;

    public ?User $user;

    public string $resourceName;

    public function __construct(
        public BookingRequest $booking,
        public string $updateMessage,
        public bool $unplaced,
    ) {
        $this->booking->loadMissing(['resource', 'vehicles', 'facilities', 'user']);
        $this->user = $this->booking->user;
        $this->resourceName = $this->booking->requestedResources()->pluck('name')->implode(', ')
            ?: ($this->booking->resource?->name ?? 'Unknown Resource');
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->unplaced
                ? 'Booking update | Relocation needed | #'.$this->booking->booking_id
                : 'Booking update | New schedule | #'.$this->booking->booking_id,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.booking.priority-event-update',
        );
    }
}
