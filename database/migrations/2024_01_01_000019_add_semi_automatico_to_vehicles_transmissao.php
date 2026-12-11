<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Acrescenta 'semi_automatico' aos valores aceitos em vehicles.transmissao.
 *
 * Em 11/12/2026 uma das lojas registrou uma venda com uma Honda Biz 125 (moto de
 * câmbio semi-automático) na troca. O formulário oferecia "Semi-automático",
 * mas o enum do banco não tinha o valor: o MySQL recusou com "Data truncated
 * for column 'transmissao'" e a tela deu 500.
 */
class AddSemiAutomaticoToVehiclesTransmissao extends Migration
{
    private const ANTES  = ['manual', 'automatico', 'automatizado', 'cvt'];
    private const DEPOIS = ['manual', 'automatico', 'automatizado', 'cvt', 'semi_automatico'];

    public function up()
    {
        $this->trocarValores(self::ANTES, self::DEPOIS);
    }

    public function down()
    {
        // O valor deixa de existir: quem o usa passa para o mais próximo.
        DB::table('vehicles')
            ->where('transmissao', 'semi_automatico')
            ->update(['transmissao' => 'automatizado']);

        $this->trocarValores(self::DEPOIS, self::ANTES);
    }

    private function trocarValores(array $de, array $para): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'mysql') {
            // Mantém NOT NULL, o padrão e a collation que a coluna já tem.
            $coluna    = DB::selectOne("SHOW FULL COLUMNS FROM vehicles WHERE Field = 'transmissao'");
            $collation = $coluna->Collation;

            DB::statement(sprintf(
                "ALTER TABLE vehicles MODIFY transmissao ENUM(%s) COLLATE %s NOT NULL DEFAULT 'manual'",
                $this->lista($para, "','"),
                $collation
            ));

            return;
        }

        if ($driver === 'sqlite') {
            $this->recriarTabelaSqlite(
                '"transmissao" in (' . $this->lista($de, "', '") . ')',
                '"transmissao" in (' . $this->lista($para, "', '") . ')'
            );
        }
    }

    private function lista(array $valores, string $separador): string
    {
        return "'" . implode($separador, $valores) . "'";
    }

    /**
     * No SQLite (usado nos testes) o enum vira um CHECK dentro do CREATE TABLE,
     * e CHECK não se altera com ALTER TABLE. Segue o roteiro da documentação do
     * SQLite: cria a tabela nova com o CHECK trocado, copia as linhas, apaga a
     * antiga, renomeia e recria os índices. As chaves estrangeiras ficam
     * desligadas durante a troca para o DROP não apagar fotos, vendas etc. em
     * cascata.
     */
    private function recriarTabelaSqlite(string $checkAntigo, string $checkNovo): void
    {
        $criar = DB::selectOne("select sql from sqlite_master where type = 'table' and name = 'vehicles'")->sql;

        if (!str_contains($criar, $checkAntigo)) {
            throw new RuntimeException('Definição de vehicles.transmissao diferente da esperada: ' . $checkAntigo);
        }

        $criar   = str_replace($checkAntigo, $checkNovo, $criar);
        $criar   = preg_replace('/^CREATE TABLE "vehicles"/i', 'CREATE TABLE "vehicles_tmp"', $criar);
        $indices = DB::select("select sql from sqlite_master where type = 'index' and tbl_name = 'vehicles' and sql is not null");

        Schema::disableForeignKeyConstraints();

        DB::statement($criar);
        DB::statement('insert into "vehicles_tmp" select * from "vehicles"');
        DB::statement('drop table "vehicles"');
        DB::statement('alter table "vehicles_tmp" rename to "vehicles"');

        foreach ($indices as $indice) {
            DB::statement($indice->sql);
        }

        Schema::enableForeignKeyConstraints();
    }
}
