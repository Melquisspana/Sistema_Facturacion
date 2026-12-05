<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Posición del producto en la orden de compra (aprobado por el dueño el 04/12/2026).
 *
 * Reemplaza la lista fija que estaba en el código: el CCF, su editor y Sacar pedido
 * ordenan los productos por este número (App\Support\Dte\OrdenProductosOc). Opcional:
 * vacío va al final, por nombre; con el mismo número salen juntos, por nombre.
 *
 * Sin índice (se lee una vez por pedido, junto con el resto de los productos) y sin datos:
 * los números se cargan desde la ficha del producto o con `productos:cargar-orden-oc`.
 *
 * Al desplegar: mientras ningún producto tenga número, todo sale por nombre, también el
 * numItem de los CCF que se emitan. Por eso, con el sistema todavía en mantenimiento y justo
 * después de esta migración, se corre `productos:cargar-orden-oc <archivo> --aplicar` y se
 * comprueba que termine con «Diferencias de orden entre el archivo y la base: 0».
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('productos', function (Blueprint $table) {
            $table->unsignedSmallInteger('posicion_oc')->nullable()->after('codigo_barra')
                ->comment('Posición en la orden de compra (1 a 999). NULL: al final, por nombre');
        });
    }

    public function down(): void
    {
        Schema::table('productos', function (Blueprint $table) {
            $table->dropColumn('posicion_oc');
        });
    }
};
