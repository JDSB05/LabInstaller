# Excerpt from labinstaller.ps1 (the agent that runs on every lab PC at each logon).
# Runs Chocolatey, classifies known errors, applies a fix and retries; the server decides the strategy.

<#  Corre o choco capturando saída e código de saída.  #>
function Invoke-Choco {
    param(
        [Parameter(Mandatory)][string[]]$Argumentos,
        [Parameter(Mandatory)][string]$Fase,
        [Parameter(Mandatory)][string]$Nome
    )
    $exe = Get-ChocoExe
    if (-not $exe) { throw "choco.exe não encontrado." }

    $psi = [Diagnostics.ProcessStartInfo]::new()
    $psi.FileName               = $exe
    $psi.Arguments              = ($Argumentos -join ' ')
    $psi.RedirectStandardOutput = $true
    $psi.RedirectStandardError  = $true
    $psi.UseShellExecute        = $false
    $psi.CreateNoWindow         = $true

    $p = [Diagnostics.Process]::Start($psi)
    $out = $p.StandardOutput.ReadToEnd()
    $err = $p.StandardError.ReadToEnd()

    if (-not $p.WaitForExit($StepTimeoutSec * 1000)) {
        try { $p.Kill() } catch { }
        throw "Tempo esgotado ($StepTimeoutSec s) na fase '$Fase' de $Nome."
    }
    $codigo = $p.ExitCode

    $resumo = (($out + "`n" + $err) -split "`r?`n" |
               Where-Object { $_ -match '(?i)error|warning|falh|exit|instal' } |
               Select-Object -Last 6) -join ' | '

    Log-Info "choco $Fase [$Nome] exit=$codigo"
    if ($resumo) { Log-Info "  -> $resumo" }

    # 0 = ok, 1641/3010 = ok mas pede reinício, 2 = nada a fazer (enhanced exit codes)
    return [pscustomobject]@{
        Codigo   = $codigo
        Saida    = $out + "`n" + $err
        Resumo   = $resumo
        Sucesso  = ($codigo -in 0, 2, 1641, 3010)
        PedeBoot = ($codigo -in 1641, 3010)
    }
}

<#
    Classifica um erro do choco e devolve a correcção a aplicar.
    É isto que faz o agente resolver sozinho em vez de desistir.
#>
function Get-CorreccaoParaErro {
    param([string]$Texto, [int]$Codigo)

    if ($Codigo -eq 1618 -or $Texto -match '(?i)another installation|already in progress') {
        return @{ Tipo = 'esperar_msi';   Descricao = 'outro instalador MSI a decorrer' }
    }
    if ($Texto -match '(?i)checksum|hashes do not match|hash.{0,20}did not match') {
        return @{ Tipo = 'limpar_cache';  Descricao = 'checksum não corresponde (download corrompido)' }
    }
    if ($Texto -match '(?i)not enough space|disk.{0,12}full|no space left') {
        return @{ Tipo = 'libertar_disco'; Descricao = 'sem espaço em disco' }
    }
    if ($Codigo -eq 1603 -or $Texto -match '(?i)fatal error during installation') {
        return @{ Tipo = 'purgar';        Descricao = 'erro fatal do MSI (1603)' }
    }
    if ($Texto -match '(?i)unable to (connect|download)|timed out|remote name could not be resolved|(50[0-9]) ') {
        return @{ Tipo = 'esperar_rede';  Descricao = 'problema de rede ou servidor ocupado' }
    }
    if ($Texto -match '(?i)pending.{0,12}reboot|restart.{0,12}required') {
        return @{ Tipo = 'reboot_pendente'; Descricao = 'reinício pendente' }
    }
    if ($Texto -match '(?i)access.{0,40}denied|unauthorizedaccess|denied access') {
        return @{ Tipo = 'msi_servico';   Descricao = 'acesso negado' }
    }
    if ($Texto -match '(?i)\b(401|403)\b|forbidden|unauthorized') {
        return @{ Tipo = 'refazer_fonte'; Descricao = 'o feed recusou as credenciais' }
    }
    return $null
}

function Invoke-Correccao {
    param([hashtable]$Correccao, [string]$Nome)
    switch ($Correccao.Tipo) {
        'esperar_msi'     { Wait-MsiLivre -MaxSegundos 300 | Out-Null; return $true }
        'limpar_cache'    { Clear-ResiduosChoco -Nome $Nome; return $true }
        'libertar_disco'  { return ((Repair-EspacoDisco) -gt 0.2) }
        'purgar'          { Clear-ResiduosChoco -Nome $Nome -Profundo; return $true }
        'esperar_rede'    { Log-Fix "A aguardar 45s antes de repetir."; Start-Sleep -Seconds 45; return $true }
        'msi_servico'     { return (Repair-WindowsInstaller) }
        'refazer_fonte'   { Ensure-FonteChoco; return $true }
        'reboot_pendente' { return $false }   # não se resolve sem reiniciar
        default           { return $false }
    }
}

function Clear-ResiduosChoco {
    param([Parameter(Mandatory)][string]$Nome, [switch]$Profundo)
    $base = $env:ChocolateyInstall
    if (-not $base) { return }

    foreach ($p in @("$base\lib-bad\$Nome", "$base\.chocolatey\$Nome*")) {
        Remove-Item $p -Recurse -Force -ErrorAction SilentlyContinue
    }
    Get-ChildItem "$base\cache" -Filter "$Nome*" -Recurse -ErrorAction SilentlyContinue |
        Remove-Item -Recurse -Force -ErrorAction SilentlyContinue

    if ($Profundo) {
        Remove-Item "$base\lib\$Nome" -Recurse -Force -ErrorAction SilentlyContinue
        Log-Fix "Resíduos de '$Nome' removidos (limpeza profunda)."
    } else {
        Log-Fix "Cache de '$Nome' limpa."
    }
}
#endregion

#region ========= INSTALAÇÃO / DESINSTALAÇÃO =========
<#
    Executa uma operação sobre um pacote, aplicando a estratégia que o servidor
    mandou e tentando corrigir sozinho os erros conhecidos.

    Devolve @{ Estado; Detalhe; Duracao }
#>
function Invoke-Operacao {
    param(
        [Parameter(Mandatory)][string]$Nome,
        [Parameter(Mandatory)][string]$Versao,
        [string]$Operacao   = 'install',
        [string]$Estrategia = 'normal'
    )
    $t0 = Get-Date
    $credenciais = @('--source', "`"$ChocoSource`"", '--user', 'api', '--password', "`"$ProGetApiKey`"")
    $comuns      = @('--no-progress', '--confirm', '--timeout', $StepTimeoutSec)

    # ── Desinstalação ────────────────────────────────────────────────────────
    if ($Operacao -eq 'uninstall') {
        $instalada = Get-VersaoInstalada -Nome $Nome
        if (-not $instalada) {
            return @{ Estado = 'UNINSTALLED'; Detalhe = 'já não estava instalado'
                      Duracao = [int]((Get-Date) - $t0).TotalSeconds }
        }
        $r = Invoke-Choco -Nome $Nome -Fase 'uninstall' `
                -Argumentos (@('uninstall', $Nome, '-y', '--remove-dependencies') + $comuns)
        if ($r.Sucesso) {
            Clear-ResiduosChoco -Nome $Nome
            return @{ Estado = 'UNINSTALLED'; Detalhe = ''
                      Duracao = [int]((Get-Date) - $t0).TotalSeconds }
        }
        # Falhou: tentar limpeza forçada — o objectivo é o pacote sair.
        Clear-ResiduosChoco -Nome $Nome -Profundo
        if (-not (Get-VersaoInstalada -Nome $Nome)) {
            return @{ Estado = 'UNINSTALLED'; Detalhe = 'removido por limpeza forçada'
                      Duracao = [int]((Get-Date) - $t0).TotalSeconds }
        }
        return @{ Estado = 'UNINSTALL_FAILED'; Detalhe = $r.Resumo
                  Duracao = [int]((Get-Date) - $t0).TotalSeconds }
    }

    # ── Instalação / actualização ────────────────────────────────────────────
    $instalada = Get-VersaoInstalada -Nome $Nome

    # A estratégia 'purge' começa sempre por limpar tudo o que houver.
    if ($Estrategia -eq 'purge') {
        Log-Fix "Estratégia 'purge' para $Nome — a remover instalação anterior."
        Clear-ResiduosChoco -Nome $Nome -Profundo
        if ($instalada) {
            Invoke-Choco -Nome $Nome -Fase 'purge/uninstall' `
                -Argumentos (@('uninstall', $Nome, '-y', '--remove-dependencies') + $comuns) | Out-Null
            Clear-ResiduosChoco -Nome $Nome -Profundo
        }
        $instalada = $null
    }

    if ($instalada -eq $Versao -and $Estrategia -eq 'normal') {
        return @{ Estado = 'OK'; Detalhe = "já instalado na versão $Versao"
                  Duracao = [int]((Get-Date) - $t0).TotalSeconds }
    }

    $verbo   = if ($instalada) { 'upgrade' } else { 'install' }
    $cmdArgs = @($verbo, $Nome, '-y', '--version', $Versao) + $credenciais + $comuns
    if ($Estrategia -eq 'force') { $cmdArgs += '--force' }

    $ultimoErro = ''
    for ($tentativa = 1; $tentativa -le $PerStepRetries; $tentativa++) {

        $r = Invoke-Choco -Nome $Nome -Fase "$verbo/$Estrategia" -Argumentos $cmdArgs

        if ($r.Sucesso) {
            $estado = if ($r.PedeBoot)          { 'INSTALLED' }
                      elseif ($Estrategia -eq 'purge') { 'REINSTALLED' }
                      elseif ($Estrategia -eq 'force') { 'REPAIRED' }
                      elseif ($instalada)       { 'UPGRADED' }
                      else                      { 'INSTALLED' }
            $detalhe = if ($r.PedeBoot) { 'concluído; o posto pede reinício' } else { '' }
            return @{ Estado = $estado; Detalhe = $detalhe
                      Duracao = [int]((Get-Date) - $t0).TotalSeconds }
        }

        $ultimoErro = if ($r.Resumo) { $r.Resumo } else { "código de saída $($r.Codigo)" }

        # ── Tentar perceber e corrigir ───────────────────────────────────────
        $fix = Get-CorreccaoParaErro -Texto $r.Saida -Codigo $r.Codigo
        if (-not $fix) {
            Log-Warn "$Nome falhou sem correcção conhecida: $ultimoErro"
            break
        }

        Log-Fix "$Nome — detectado: $($fix.Descricao). A corrigir (tentativa $tentativa)."
        $corrigiu = Invoke-Correccao -Correccao $fix -Nome $Nome

        if ($fix.Tipo -eq 'reboot_pendente') {
            return @{ Estado = 'REBOOT_REQUIRED'
                      Detalhe = 'é preciso reiniciar o posto antes de instalar'
                      Duracao = [int]((Get-Date) - $t0).TotalSeconds }
        }
        if (-not $corrigiu) {
            Log-Warn "$Nome — a correcção para '$($fix.Descricao)' não resolveu."
            $ultimoErro = "$($fix.Descricao): $ultimoErro"
            break
        }

        # o purge implica reinstalar de raiz
        if ($fix.Tipo -eq 'purgar') {
            $cmdArgs = @('install', $Nome, '-y', '--version', $Versao) + $credenciais + $comuns + @('--force')
        }
        Start-Sleep -Seconds ($RetryBackoffSec * $tentativa)
    }

    return @{ Estado = 'FAILED'; Detalhe = $ultimoErro
              Duracao = [int]((Get-Date) - $t0).TotalSeconds }
}
