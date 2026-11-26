<?php

namespace Tests\Live;

use App\Support\Database\BaselineSchema;
use Illuminate\Support\Facades\DB;

/**
 * Database yang berjalan dikenali sebagai sudah terpasang, jadi migration schema dasar
 * tidak pernah memasang ulang di sana. Hanya membaca.
 */
class BaselineSchemaTest extends LiveTestCase
{
    public function test_database_berjalan_terbaca_lengkap_dan_prasyarat_terpenuhi(): void
    {
        $this->assertSame(BaselineSchema::INSTALLED, BaselineSchema::state());
        $this->assertSame([], BaselineSchema::missingPrerequisites());
    }

    public function test_tanpa_ketergantungan_supabase_dan_fungsi_sinyal_terpasang(): void
    {
        $this->assertNotNull(DB::scalar("select to_regprocedure('public.signal_topic(text)')"));
        $this->assertNotNull(DB::scalar("select to_regclass('public.auth_links')"));
        // Tidak ada FK dari schema public ke schema lain (dulu auth.users).
        $this->assertSame(0, (int) DB::scalar(
            "select count(*) from pg_constraint c join pg_class t on t.oid = c.conrelid join pg_namespace n on n.oid = t.relnamespace
             join pg_class r on r.oid = c.confrelid join pg_namespace rn on rn.oid = r.relnamespace
             where c.contype = 'f' and n.nspname = 'public' and rn.nspname <> 'public'"
        ));
    }
}
