<?php
declare(strict_types=1);
require_once __DIR__.'/transactions.php';

/** Explicit CLI maintenance only: preserve the abandoned cycle and all receipts. */
function pipeline_supersede_paused_cycle(PDO $db, int $expectedCycle): array {
    if ($expectedCycle < 1) throw new InvalidArgumentException('Invalid expected cycle');
    return v2_atomic($db, function () use ($db, $expectedCycle): array {
        $control = $db->query('SELECT active_cycle,paused FROM pipeline_control WHERE id=1 FOR UPDATE')->fetch(PDO::FETCH_ASSOC);
        if (!$control || !(int)$control['paused']) throw new DomainException('Pause the pipeline before replacing a cycle');
        $query = $db->prepare('SELECT state FROM pipeline_cycles WHERE id=? FOR UPDATE');
        $query->execute([$expectedCycle]);
        $state = $query->fetchColumn();
        if ($control['active_cycle'] === null && $state === 'superseded') {
            return ['state'=>'superseded','cycle'=>$expectedCycle,'paused'=>true,'checkpoints_preserved'=>true];
        }
        if ((int)$control['active_cycle'] !== $expectedCycle || !in_array($state, ['play','steam','index'], true)) {
            throw new DomainException('Active cycle changed; refusing replacement');
        }
        $db->prepare("UPDATE pipeline_cycles SET state='superseded' WHERE id=?")->execute([$expectedCycle]);
        $db->exec('UPDATE pipeline_control SET active_cycle=NULL WHERE id=1');
        return ['state'=>'superseded','cycle'=>$expectedCycle,'paused'=>true,'checkpoints_preserved'=>true];
    });
}

/**
 * Change only the host-owned pause flag under the controller's existing lock.
 * The scheduler dispatches/resumes work on its next tick; web requests never
 * dispatch GitHub jobs, reset receipts, rebuild indexes, or cancel jobs.
 */
function pipeline_set_paused(PDO $db, bool $paused): array {
    return v2_atomic($db, function () use ($db, $paused): array {
        $row = $db->query('SELECT active_cycle,paused FROM pipeline_control WHERE id=1 FOR UPDATE')->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new DomainException('Pipeline control is unavailable.');
        }
        $activeCycle = $row['active_cycle'] === null ? null : (int)$row['active_cycle'];
        if (!$paused && $activeCycle !== null) {
            $query = $db->prepare('SELECT state FROM pipeline_cycles WHERE id=?');
            $query->execute([$activeCycle]);
            if (!in_array($query->fetchColumn(), ['play', 'steam', 'index'], true)) {
                throw new DomainException('The saved pipeline cycle requires repair before resuming.');
            }
        }
        $changed = (bool)$row['paused'] !== $paused;
        if ($changed) {
            $query = $db->prepare('UPDATE pipeline_control SET paused=? WHERE id=1');
            $query->execute([$paused ? 1 : 0]);
        }
        return [
            'changed' => $changed,
            'paused' => $paused,
            'active_cycle' => $activeCycle,
            'next_step' => $paused ? 'paused' : ($activeCycle === null ? 'start_cycle' : 'resume_cycle'),
            'checkpoints_preserved' => true,
            'github_jobs_cancelled' => false,
        ];
    });
}
