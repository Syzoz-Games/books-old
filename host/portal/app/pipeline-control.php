<?php
declare(strict_types=1);

/** Admin authorization, CSRF and JSON size checks belong to sync-data.php. */
function management_pipeline_action(PDO $db, array $input): array {
    if (array_keys($input) !== ['action'] || !is_string($input['action']) || !in_array($input['action'], ['pause', 'resume'], true)) {
        throw new InvalidArgumentException('Choose pause or resume for the catalog pipeline.');
    }
    return ['action' => $input['action']] + pipeline_set_paused($db, $input['action'] === 'pause');
}
