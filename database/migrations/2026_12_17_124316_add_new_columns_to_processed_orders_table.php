<?php

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

class AddNewColumnsToProcessedOrdersTable extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        Schema::table('processed_orders', function (Blueprint $table) {
            //
            $table->string('log_updates')->nullable()->after('remarks');
            $table->string('schedule_pickup')->nullable()->after('log_updates');
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('processed_orders', function (Blueprint $table) {
            //
            $table->dropColumn('log_updates');
            $table->dropColumn('schedule_pickup');
        });
    }
}
