<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ServiceTicket extends Model
{
    use HasFactory;

    protected $fillable = ['project_id', 'user_id', 'subject', 'assigned_to', 'priority', 'notes', 'status'];

    public function project()
    {
        return $this->belongsTo(Project::class);
    }

    public function assignedUser()
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function comments()
    {
        return $this->hasMany(ServiceTicketComment::class, 'service_ticket_id');
    }

    public function files()
    {
        return $this->hasMany(ServiceTicketFile::class, 'service_ticket_id');
    }

    /**
     * Who may open this ticket's details (subject, notes, comments, files):
     * Super Admin and Service Managers, the person who raised it, the person it
     * is assigned to, and any role given "View Tickets" — the permission that
     * already shows the project page's Tickets tab, whose View button opens
     * these details.
     */
    public function canBeViewedBy(User $user): bool
    {
        return $user->hasAnyRole(['Super Admin', 'Service Manager'])
            || $user->can('View Tickets')
            || (int) $this->user_id === (int) $user->id
            || (int) $this->assigned_to === (int) $user->id;
    }

    /**
     * Who may change the ticket's status / notes: the Service Manager it is
     * assigned to, or any role given "Edit Tickets" (e.g. Funding Manager).
     */
    public function canBeEditedBy(User $user): bool
    {
        return ($user->hasRole('Service Manager') && (int) $this->assigned_to === (int) $user->id)
            || $user->can('Edit Tickets');
    }

    /** Who may comment: the person who raised it, and anyone who may edit it. */
    public function canBeCommentedOnBy(User $user): bool
    {
        return (int) $this->user_id === (int) $user->id
            || $this->canBeEditedBy($user);
    }
}
