<?php
// Excerpt from src/MeshService.php — matches each PC in the LabInstaller database to its MeshCentral device
// (by MAC address first, then by hostname), only inside device groups named after a lab.

    // ─────────────────────────────────────────────────────────────────────────
    //  Correspondencia com os postos do LabInstaller
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Para cada posto do LabInstaller (id, nome, ip, mac, lab), o dispositivo do
     * MeshCentral correspondente — so dentro dos grupos com nome de laboratorio.
     * Devolve [pcId => ['no' => {...}, 'grupo' => nome, 'por' => 'mac'|'nome'] | null]
     * e, por referencia, a lista de nomes de laboratorio sem grupo no MeshCentral.
     */
    public static function corresponder(array $postos, array $nomesLabs, array $inv, ?array &$labsSemGrupo = null): array {
        $labsNorm = [];
        foreach ($nomesLabs as $l) $labsNorm[mb_strtoupper(trim((string)$l))] = true;

        // So grupos de laboratorio
        $gruposLab = [];   // meshid => nome
        foreach ($inv['grupos'] as $meshid => $nome) {
            if (isset($labsNorm[mb_strtoupper(trim($nome))])) $gruposLab[$meshid] = $nome;
        }
        $comGrupo = [];
        foreach ($gruposLab as $nome) $comGrupo[mb_strtoupper(trim($nome))] = true;
        $labsSemGrupo = array_values(array_filter($nomesLabs, fn($l) => !isset($comGrupo[mb_strtoupper(trim((string)$l))])));

        // Indices so com os dispositivos desses grupos
        $porMac = []; $porNome = [];
        foreach ($inv['nos'] as $no) {
            if (!isset($gruposLab[$no['meshid']])) continue;
            foreach ($no['macs'] as $m) $porMac[$m][] = $no;
            foreach (array_unique(array_filter([mb_strtoupper($no['rname']), mb_strtoupper($no['nome'])])) as $n) $porNome[$n][] = $no;
        }

        $escolher = function (array $cands) {
            usort($cands, fn($a, $b) => [(int)$b['ligado'], $b['ultimo']] <=> [(int)$a['ligado'], $a['ultimo']]);
            return $cands[0];
        };

        $res = [];
        foreach ($postos as $pc) {
            $id  = (int)$pc['id'];
            $mac = self::normalizarMac((string)($pc['mac'] ?? ''));
            $nome = mb_strtoupper(trim((string)($pc['nome'] ?? '')));

            $no = null; $por = null;
            if ($mac !== '' && !empty($porMac[$mac]))        { $no = $escolher($porMac[$mac]);  $por = 'mac'; }
            elseif ($nome !== '' && !empty($porNome[$nome])) { $no = $escolher($porNome[$nome]); $por = 'nome'; }

            $res[$id] = $no ? ['no' => $no, 'grupo' => $gruposLab[$no['meshid']], 'por' => $por] : null;
        }
        return $res;
    }
