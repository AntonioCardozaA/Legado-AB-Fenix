<?php

namespace Tests\Unit;

use App\Support\Lef52124Equipment;
use PHPUnit\Framework\TestCase;

class Lef52124EquipmentTest extends TestCase
{
    public function test_pasteurizadora_machine_matching_accepts_import_name_variants(): void
    {
        $equipment = Lef52124Equipment::Pasteurizadora;

        $this->assertTrue($equipment->matchesMachine('PASTEURIZADOR DE BOTELLAS'));
        $this->assertTrue($equipment->matchesMachine('PASTEURIZADORA DE BOTELLAS'));
        $this->assertTrue($equipment->matchesMachine('PASTERIZADOR TUNEL'));
        $this->assertFalse($equipment->matchesMachine('LLENADORA'));
    }
}
