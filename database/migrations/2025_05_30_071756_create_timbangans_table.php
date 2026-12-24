<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateTimbangansTable extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        Schema::create('timbangans', function (Blueprint $table) {
            $table->id();
            $table->string('timbangan');
            $table->string('type');
            $table->string('process_order');
            $table->string('stand_weight');
            $table->string('plant');
            $table->string('resource');
            $table->string('box_type');
            $table->date('packing_date');

            $table->string('tracking_box');
            $table->string('grade');
            $table->string('stand_wof_wt');
            $table->string('material_no');
            $table->string('material_group');
            $table->string('product_group');
            $table->string('carton_no');

            $table->string('no_bobbins');
            $table->string('gross');
            $table->string('tare');
            $table->string('description');
            $table->string('uom');
            $table->string('gr_location');
            $table->string('pallet_no');

            $table->string('merge');
            $table->string('pallet_weight');
            $table->string('net');
            $table->string('actual');
            $table->string('entity_name');
            $table->string('quality_comment');
            $table->string('packed_by');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('timbangans');
    }
}
