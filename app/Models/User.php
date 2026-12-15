<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Lab404\Impersonate\Models\Impersonate;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, HasRoles, Impersonate, Notifiable, SoftDeletes;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'username',
        'user_type_id',
        'image',
        'phone',
        'sales_partner_id',
        'overwrite_base_price',
        'overwrite_panel_price',
        'email_preference',
        'email_opt_outs',
        'address',
        'latitude',
        'longitude',
    ];

    protected $with = ['roles'];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
        'email_opt_outs' => 'array',
    ];

    /**
     * Get the name of the unique identifier for the user.
     *
     * @return string
     */
    public function username()
    {
        return 'username';
    }

    /**
     * Whether this user wants the given system email. `email_preference` is the
     * master switch; `email_opt_outs` lists the template keys switched off on
     * their profile (null = none). A template they have never seen is on.
     */
    public function wantsEmail(string $templateKey): bool
    {
        return ! empty($this->email)
            && (bool) $this->email_preference
            && ! in_array($templateKey, $this->email_opt_outs ?? [], true);
    }

    public function type()
    {
        return $this->belongsTo(UserType::class, "user_type_id", "id");
    }

    public function employee()
    {
        return $this->belongsTo(Employee::class, "id", "user_id");
    }

    public function salesPartner()
    {
        return $this->belongsTo(SalesPartner::class, "sales_partner_id", "id")->withTrashed();
    }

    public function scopeFilterByRole($query, $rolename)
    {
        return $query->whereHas("roles", function ($query) use ($rolename) {
            $query->where("name", $rolename);
        });
    }

    /**
     * A user who works the Zones module and nothing else: they hold the Funding
     * Manager role and no other. Such a user has no Operations side, so the
     * Operations|Zones switch is pointless for them and the parts of the project
     * page that belong to operations (department fields, the department move
     * bar) are hidden.
     *
     * Holding Funding Manager ALONGSIDE another role leaves that other role's
     * rights untouched.
     */
    public function isZoneOnlyUser(): bool
    {
        $roles = $this->getRoleNames();

        return $roles->count() === 1
            && $roles->first() === config('zones.role', 'Funding Manager');
    }

    /**
     * May change who a project is assigned to and its card note - from the
     * project page's "Assigned:" control or from a card on the projects board.
     * The same three roles the project page has always shown the control to;
     * the server checks it too, since the board puts it one click away.
     */
    public function canAssignProjects(): bool
    {
        return $this->hasAnyRole(['Super Admin', 'Admin', 'Manager']);
    }

    /** Holds the Funding Manager role, on its own or beside others. */
    public function isFundingManager(): bool
    {
        return $this->hasRole(config('zones.role', 'Funding Manager'));
    }

    public function canImpersonate(): bool
    {
        return $this->hasRole('Super Admin');
    }
    public function canBeImpersonated(): bool
    {
        return !$this->hasRole('Super Admin');
    }

    // public function notifications()
    // {
    //     return $this->hasMany(Notification::class, 'notifiable_id', 'id')->where('notifiable_type', 'App\Models\User');
    // }
    // public function unreadNotifications()
    // {
    //     return $this->hasMany(Notification::class, 'notifiable_id', 'id')->whereNull('read_at');
    // }
}
