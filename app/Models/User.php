<?php

namespace App\Models;

use App\Enums\RolSistema;
use App\Models\Planilla\PlanillaEmpleado;
use App\Observers\UserObserver;
use App\Services\Planilla\NombreUnico;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Schema;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Permission\Traits\HasRoles;

#[ObservedBy([UserObserver::class])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, LogsActivity, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'activo',
        'cuenta_externa',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'activo' => 'boolean',
            'cuenta_externa' => 'boolean',
        ];
    }

    /**
     * Auditoría: registra name/email/activo/cuenta_externa. NUNCA el password.
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['name', 'email', 'activo', 'cuenta_externa'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName('usuario')
            ->setDescriptionForEvent(fn (string $evento) => match ($evento) {
                'created' => 'creó el usuario',
                'updated' => 'actualizó el usuario',
                'deleted' => 'eliminó el usuario',
                default => $evento,
            });
    }

    /**
     * La persona de campo que corresponde a este usuario, si alguien las enlazó.
     *
     * Reemplaza a `salidasRuta()`, que asumía que «quien sale a ruta ya es usuario del
     * sistema». Resultó falso: los vendedores no tienen login ni deben tenerlo, así que el
     * catálogo de quienes salen pasó a ser {@see PersonalRuta} y las salidas de un usuario
     * se consultan a través de él —cuando existe—.
     */
    public function personalRuta(): HasOne
    {
        return $this->hasOne(PersonalRuta::class, 'user_id');
    }

    /**
     * La persona de Personal que usa esta cuenta, si está enlazada. Cuentas como la del
     * administrador pueden no tenerla.
     */
    public function planillaEmpleado(): HasOne
    {
        return $this->hasOne(PlanillaEmpleado::class, 'user_id');
    }

    /**
     * Si tiene ficha en Personal, su nombre es el de la ficha y solo se cambia ahí
     * ({@see NombreUnico}). Las cuentas externas no tienen ficha.
     */
    public function tieneFichaEnPersonal(): bool
    {
        return Schema::hasTable('planilla_empleados') && $this->planillaEmpleado()->exists();
    }

    /**
     * Jefatura solo mira los documentos: en Documentos fiscales cada uno le abre su PDF,
     * nunca la ficha de datos (Melqui, 12/11/2026). Va por rol y no por permiso porque un
     * permiso nuevo habría que crearlo a mano en producción; lo que puede ver no cambia.
     */
    public function abreDocumentosComoPdf(): bool
    {
        return $this->hasRole(RolSistema::Jefatura->value);
    }

    /**
     * El aviso sin internet le muestra cómo entrar por la red del local, que es solo de la
     * oficina (06/12/2026). El vendedor no la ve: es quien entra a «Clientes»
     * (`rutas.pedidos.ver`) sin `rutas.ver`, el mismo criterio de rutas/clientes/index y show.
     */
    public function veRedDelLocal(): bool
    {
        return ! ($this->can('rutas.pedidos.ver') && ! $this->can('rutas.ver'));
    }
}
