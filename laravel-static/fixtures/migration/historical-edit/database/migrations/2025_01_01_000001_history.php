<?php
return new class extends Migration {
    public function up(): void {
        Schema::table('members', function (Blueprint $table) {
            $table->dropColumn('nickname');
        });
    }
    public function down(): void {}
};
