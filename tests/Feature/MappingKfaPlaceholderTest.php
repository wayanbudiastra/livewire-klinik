<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Tombol dan halaman placeholder Mapping KFA di Master Barang.
 */
class MappingKfaPlaceholderTest extends TestCase
{
    use DatabaseTransactions;

    public function test_apoteker_bisa_membuka_halaman_mapping_kfa(): void
    {
        $admin = User::create([
            'nama' => 'Apoteker KFA', 'email' => 'admin-kfa-'.uniqid().'@example.test',
            'password' => Hash::make('password'), 'is_active' => true,
        ]);
        $admin->assignRole('apoteker');
        $this->actingAs($admin);

        $this->get(route('inventory.kfa.index'))
            ->assertOk()
            ->assertSee('Mapping KFA')
            ->assertSee('klik tombol KFA di barisnya');
    }

    public function test_pengguna_tanpa_izin_obat_tidak_bisa_membuka_mapping_kfa(): void
    {
        $user = User::create([
            'nama' => 'Tanpa Izin', 'email' => 'tanpa-izin-kfa-'.uniqid().'@example.test',
            'password' => Hash::make('password'), 'is_active' => true,
        ]);
        $this->actingAs($user);

        $this->get(route('inventory.kfa.index'))->assertForbidden();
    }
}
