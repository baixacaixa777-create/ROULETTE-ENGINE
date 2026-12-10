<?php

declare(strict_types=1);

namespace RouletteEngine\Telegram;

final class TelegramFormatter
{
    private const SIMULATION_FOOTER = 'Nada passa despercebido. 18+ | Jogue com responsabilidade.';
    private const OBSERVATION_FOOTER = 'Nada passa despercebido. 18+ | Jogue com responsabilidade.';
    private const PLAY_URL = 'https://www.tanobolso.vip/?inviteCode=C555694A7494&modal=register';

    public function __construct(
        private readonly string $statisticsUrl = '',
        private readonly string $methodologyUrl = '',
    ) {
        foreach ([$statisticsUrl, $methodologyUrl] as $url) {
            if ($url !== '' && (!filter_var($url, FILTER_VALIDATE_URL)
                || strtolower((string) parse_url($url, PHP_URL_SCHEME)) !== 'https')) {
                throw new \InvalidArgumentException('Telegram button URLs must be valid HTTPS URLs.');
            }
        }
    }

    public function corvoProjection(int $triggerNumber, array $doubleColumns): string
    {
        return $this->projectionCard($triggerNumber, $doubleColumns);
    }

    public function corvoDirectWin(int $number, ?int $column, int $totalWins): string
    {
        return $this->frame(
            '✅ <b>WIN DIRETO</b>',
            '🎲 Número: <b>' . $number . '</b>' . "\n" .
            '📊 Coluna: <b>' . self::columnLabel($column) . '</b>' . "\n\n" .
            '🏆 Acertos teóricos auditados no dia: <b>' . $totalWins . '</b>',
            self::SIMULATION_FOOTER
        );
    }

    public function corvoG1Win(int $number, ?int $column, int $totalWins): string
    {
        return $this->frame(
            '✅ <b>WIN G1</b>',
            '🎲 Número: <b>' . $number . '</b>' . "\n" .
            '📊 Coluna: <b>' . self::columnLabel($column) . '</b>' . "\n\n" .
            '🏆 Acertos teóricos auditados no dia: <b>' . $totalWins . '</b>' . "\n" .
            '📊 Resultado do ciclo: <b>0 unidades</b>',
            self::SIMULATION_FOOTER
        );
    }

    public function corvoG1Pending(int $number, ?int $column): string
    {
        return $this->frame(
            '⚠️ <b>G1 PENDENTE</b>',
            '🎲 Número: <b>' . $number . '</b>' . "\n" .
            '📊 Coluna: <b>' . self::columnLabel($column) . '</b>' . "\n\n" .
            '⏳ Aguardando o próximo resultado.',
            self::SIMULATION_FOOTER
        );
    }

    public function corvoRed(?int $number = null, ?int $column = null): string
    {
        $result = $number === null ? '' : '🎲 Número: <b>' . $number . '</b>' . "\n" .
            '📊 Coluna: <b>' . self::columnLabel($column) . '</b>' . "\n\n";
        return $this->frame(
            '❌ <b>RED</b>',
            $result . '📊 Encerrando ciclo...' . "\n" .
            '📋 Gerando relatório de desempenho.',
            self::SIMULATION_FOOTER
        );
    }

    public function corvoCycleReport(array $state): string
    {
        $daily = is_array($state['daily_counts'] ?? null) ? $state['daily_counts'] : [];
        $legacy = is_array($state['legacy_totals'] ?? null) ? $state['legacy_totals'] : [];
        $winsDirect = array_key_exists('wins_direct', $daily)
            ? max(0, (int) $daily['wins_direct'])
            : max(0, (int) ($state['wins_direct'] ?? 0) - (int) ($legacy['wins_direct'] ?? 0));
        $winsG1 = array_key_exists('wins_g1', $daily)
            ? max(0, (int) $daily['wins_g1'])
            : max(0, (int) ($state['wins_g1'] ?? 0) - (int) ($legacy['wins_g1'] ?? 0));
        $losses = array_key_exists('losses', $daily)
            ? max(0, (int) $daily['losses'])
            : max(0, (int) ($state['losses'] ?? 0) - (int) ($legacy['losses'] ?? 0));
        $totalWins = $winsDirect + $winsG1;
        $resolved = $totalWins + $losses;
        $hitRate = $resolved === 0 ? 0.0 : ($totalWins / $resolved) * 100;
        $winsRun = max(0, (int) ($state['red_streak_snapshot'] ?? $state['consecutive_wins'] ?? 0));
        return $this->frame(
            '❌ <b>RELATÓRIO APÓS RED</b>',
            '🔥 WINs consecutivos: <b>' . $winsRun . '</b>' . "\n" .
            '🏆 WINs acumulados no dia: <b>' . $totalWins . '</b>' . "\n" .
            '✅ WIN DIRETO: <b>' . $winsDirect . '</b>' . "\n" .
            '✅ WIN G1: <b>' . $winsG1 . '</b>' . "\n" .
            '❌ REDs acumulados no dia: <b>' . $losses . '</b>' . "\n" .
            '🎯 Assertividade: <b>' . number_format($hitRate, 2, ',', '.') . '%</b>' . "\n" .
            '📋 Total de ciclos resolvidos: <b>' . $resolved . '</b>' . "\n\n" .
            '🔄 Iniciando novo ciclo...',
            self::SIMULATION_FOOTER
        );
    }

    public function deploymentReady(): string
    {
        return $this->frame(
            '👁️ <b>O CORVO ESTÁ DE OLHO!</b>',
            '🎡 Mesa: Immersive Roulette' . "\n" .
            '🟢 Sistema operacional' . "\n" .
            '📡 Monitoramento conectado' . "\n" .
            '🧠 Motor estatístico ativo' . "\n" .
            '🔎 Analisando os últimos resultados...',
            'Nada passa despercebido. 18+ | Jogue com responsabilidade.'
        );
    }

    /** A research preview may publish only one unambiguous double-mode selection. */
    public function researchProjection(array $projection): string
    {
        if (isset($projection['selected_mode']['mode_id'])) {
            self::assertDoubleMode((string) $projection['selected_mode']['mode_id']);
        }
        $selected = $projection['modes']['modo_duplo'] ?? $projection['selected_mode']['columns'] ?? null;
        if (!is_array($selected)) {
            $unique = [];
            foreach ($projection['strategies'] ?? [] as $strategy) {
                $columns = $strategy['modes']['modo_duplo'] ?? null;
                if (self::validDoubleColumns($columns)) {
                    $key = $columns;
                    sort($key);
                    $unique[implode('-', $key)] = $columns;
                }
            }
            if (count($unique) !== 1) {
                throw new \InvalidArgumentException('Research publication requires one unambiguous double-mode selection.');
            }
            $selected = reset($unique);
        }
        $number = $projection['based_on_number'] ?? null;
        return $this->projectionCard(is_int($number) ? $number : null, $selected);
    }

    public function patternIdentified(string $name, string $description, int $sampleSize): string
    {
        return $this->frame(
            '🔎 <b>PADRÃO ESTATÍSTICO IDENTIFICADO</b>',
            '<b>' . self::escape(self::publicPatternText($name)) . '</b>' . "\n" .
            self::escape(self::publicPatternText($description)) .
            "\nAmostra observada: " . $sampleSize . ' rodadas.',
            self::OBSERVATION_FOOTER
        );
    }

    public function virtualEvaluation(string $hypothesis, string $mode, array $metrics): string
    {
        self::assertDoubleMode($mode);
        return $this->frame(
            '🧪 <b>AVALIAÇÃO VIRTUAL</b>',
            '📊 Modo Duplo' . "\n" .
            'Tentativas: ' . (int) ($metrics['trials'] ?? 0) . ' · acertos: ' .
            (int) ($metrics['hits'] ?? 0) . ' · perdas: ' . (int) ($metrics['losses'] ?? 0),
            self::SIMULATION_FOOTER
        );
    }

    public function directHit(string $hypothesis, string $mode): string
    {
        self::assertDoubleMode($mode);
        return $this->frame('✅ <b>WIN DIRETO</b>', '📊 Modo Duplo', self::SIMULATION_FOOTER);
    }

    public function g1Hit(string $hypothesis, string $mode, int $stakeUnits): string
    {
        self::assertDoubleMode($mode);
        return $this->frame(
            '✅ <b>WIN G1</b>',
            '📊 Modo Duplo',
            self::SIMULATION_FOOTER
        );
    }

    public function fullLoss(string $hypothesis, string $mode, int $stakeUnits): string
    {
        self::assertDoubleMode($mode);
        return $this->frame('❌ <b>RED</b>', '📊 Modo Duplo', self::SIMULATION_FOOTER);
    }

    public function partialPerformance(string $period, array $metrics): string
    {
        return $this->frame(
            '📊 <b>PARCIAL DE DESEMPENHO VIRTUAL</b>',
            '<b>Período:</b> ' . self::escape($period) . "\n" .
            'Tentativas: ' . (int) ($metrics['trials'] ?? 0) . ' · acertos: ' . (int) ($metrics['hits'] ?? 0) .
            ' · perdas: ' . (int) ($metrics['losses'] ?? 0),
            self::SIMULATION_FOOTER
        );
    }


    public function publicDeliveryReport(
        string $date,
        array $summary,
        bool $daily = true
    ): string {
        if (($summary['audit_version'] ?? null) !== 1) {
            throw new \InvalidArgumentException(
                'Public report requires audited statistics.'
            );
        }

        $body = '<b>Data:</b> ' . self::escape($date) . "\n";

        $labels = [
            'VERIFIED' => '🛡 Publicação comprovada',
            'UNVERIFIED' => '⚪ Publicação não comprovada',
            'INCONCLUSIVE' => '⚠️ Auditoria inconclusiva',
        ];

        foreach ($labels as $status => $label) {
            $counts = $summary['groups'][$status] ?? null;

            if (!is_array($counts)) {
                throw new \InvalidArgumentException(
                    'Missing public audit group.'
                );
            }

            $body .= "\n<b>" . $label . "</b>\n"
                . '✅ WIN DIRETO: ' . (int) $counts['wins_direct'] . "\n"
                . '✅ WIN G1: ' . (int) $counts['wins_g1'] . "\n"
                . '❌ REDs: ' . (int) $counts['losses'] . "\n"
                . 'Primeiras rodadas sem acerto: '
                . (int) $counts['first_misses'] . "\n"
                . 'Interrupções: ' . (int) $counts['resets'] . "\n";
        }

        $body .= "\nAvaliações teóricas, não lucros reais."
            . "\nAs primeiras rodadas podem integrar ciclos G1 ou RED."
            . "\nA confirmação se refere à publicação prévia, não à entrega da mensagem de resultado. Publicação comprovada não garante vantagem estatística.";

        return $this->frame(
            $daily
                ? '🗓️ <b>RELATÓRIO DIÁRIO</b>'
                : '📋 <b>RELATÓRIO DE AUDITORIA</b>',
            $body,
            self::SIMULATION_FOOTER
        );
    }

    public function dailyReport(string $date, array $metrics): string
    {
        $counts = is_array($metrics['counts'] ?? null) ? $metrics['counts'] : [];
        $resolved = max(0, (int) ($metrics['resolved'] ?? 0));
        $hitRate = $metrics['hit_rate'] ?? null;
        return $this->frame(
            '🗓️ <b>RELATÓRIO DIÁRIO</b>',
            '<b>Data:</b> ' . self::escape($date) . "\n" .
            '✅ WIN DIRETO: ' . (int) ($counts['wins_direct'] ?? 0) . "\n" .
            '✅ WIN G1: ' . (int) ($counts['wins_g1'] ?? 0) . "\n" .
            '❌ REDs: ' . (int) ($counts['losses'] ?? 0) . "\n" .
            '⚠️ Inconclusivos: ' . (int) ($counts['inconclusive'] ?? 0) . "\n" .
            '📋 Ciclos resolvidos: ' . $resolved . "\n" .
            '🎯 Assertividade: ' . ($hitRate === null ? 'N/D' : number_format((float) $hitRate * 100, 1, ',', '.') . '%') . "\n" .
            '⏳ Pendências no fechamento: ' . count(is_array($metrics['pending_at_close'] ?? null) ? $metrics['pending_at_close'] : []),
            self::SIMULATION_FOOTER
        );
    }

    public function apiUnavailable(string $source, string $errorCode): string
    {
        return $this->frame(
            '⚠️ <b>FONTE DE DADOS INDISPONÍVEL</b>',
            'Não foi possível atualizar a fonte: ' . self::escape($source) . ".\n" .
            'Referência técnica: ' . self::escape($errorCode),
            self::OBSERVATION_FOOTER
        );
    }

    public function corvoAnalyzing(int $number): string
    {
        return $this->frame(
            '🔎 <b>O CORVO ESTÁ ANALISANDO</b>',
            '🧠 Possíveis entradas em avaliação.' . "\n" .
            '📊 Nenhuma hipótese com seleção disponível nesta rodada.' . "\n" .
            '⏳ Atualização no próximo resultado válido.' . "\n" .
            'ÚLTIMO NÚMERO: <b>' . $number . '</b>',
            self::SIMULATION_FOOTER
        );
    }

    /** Telegram inline keyboard; the public play link has its own row. */
    public function inlineKeyboard(): array
    {
        $rows = [[['text' => '🪶 JOGUE AQUI 🎰', 'url' => self::PLAY_URL]]];
        $buttons = [];
        if ($this->statisticsUrl !== '') {
            $buttons[] = ['text' => '📈 Estatísticas', 'url' => $this->statisticsUrl];
        }
        if ($this->methodologyUrl !== '') {
            $buttons[] = ['text' => '📚 Metodologia', 'url' => $this->methodologyUrl];
        }
        if ($buttons !== []) {
            $rows[] = array_values($buttons);
        }
        return ['inline_keyboard' => $rows];
    }

    private function projectionCard(?int $triggerNumber, array $doubleColumns): string
    {
        if (!self::validDoubleColumns($doubleColumns)
            || ($triggerNumber !== null && ($triggerNumber < 0 || $triggerNumber > 36))) {
            throw new \InvalidArgumentException('Projection requires two distinct roulette columns and a valid reference.');
        }
        $reference = $triggerNumber === null ? '' : "\n\n" . 'Referência: <b>' . $triggerNumber . '</b>';
        return $this->frame(
            '🔎 <b>PROJEÇÃO DO CORVO</b>',
            '🎡 Immersive Roulette' . "\n\n" .
            '🚨 <b>NOVA PROJEÇÃO!</b>' . "\n\n" .
            '📊 Modo Duplo: <b>' . self::columns($doubleColumns, ' + ') . '</b>' . "\n\n" .
            '🎲 Avaliação até G1' . "\n" .
            '⏳ Aguardando próximo resultado...' . $reference,
            self::SIMULATION_FOOTER
        );
    }

    private static function validDoubleColumns(mixed $columns): bool
    {
        if (!is_array($columns) || count($columns) !== 2) {
            return false;
        }
        $values = array_values($columns);
        return in_array($values[0], [1, 2, 3], true)
            && in_array($values[1], [1, 2, 3], true)
            && $values[0] !== $values[1];
    }

    private static function assertDoubleMode(string $mode): void
    {
        $normalized = strtolower(str_replace([' ', '-'], '_', trim($mode)));
        if (!in_array($normalized, ['modo_duplo', 'duplo'], true)) {
            throw new \InvalidArgumentException('Telegram reports require an explicitly identified double mode.');
        }
    }

    private static function publicPatternText(string $text): string
    {
        return preg_replace('/\b[a-z][a-z0-9]*(?:_[a-z0-9]+)+\b/i', 'padrão de colunas', $text) ?? '';
    }

    private function frame(string $title, string $body, string $note): string
    {
        // The public channel must never render another mode or private research metrics,
        // including when descriptive text is supplied by a caller.
        $visible = html_entity_decode(strip_tags($title . ' ' . $body), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (preg_match('/\b(?:modo[\s_-]*risco|oos|ic\s*95|roi)\b/i', $visible) === 1) {
            throw new \InvalidArgumentException('Private mode or research metrics cannot be published on Telegram.');
        }
        return '<b>🪶 CORVO DA ROLETA | FREE</b>' . "\n" .
            '━━━━━━━━━━━━━━━━━━' . "\n" .
            $title . "\n\n" . $body . "\n\n" .
            '━━━━━━━━━━━━━━━━━━' . "\n" .
            '<i>' . self::escape($note) . '</i>';
    }

    private static function columns(mixed $columns, string $separator = '-'): string
    {
        if (!is_array($columns) || $columns === []) {
            return 'indisponível';
        }
        return implode($separator, array_map(static fn (mixed $column): string => (string) (int) $column, $columns));
    }

    private static function columnLabel(?int $column): string
    {
        return $column === null ? 'zero (sem coluna)' : (string) $column;
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
