<?php

use classes\plugins\SafeMySQL;
use classes\system\Constants;
use classes\system\Hook;
use classes\system\Logger;
use classes\system\PropertyFieldContract;
use classes\system\SysClass;

// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent preserve property values while their assignments remain valid
class ModelPropertyLifecycle {

    private bool $infrastructureReady = false;

    public function __construct(array $params = []) {
        $this->ensureInfrastructure();
    }

    public function dispatchPropertyTypeRebuild(int $typeId, array $beforeTypeData = [], array $afterTypeData = [], array $options = []): array {
        $impact = $this->getPropertyTypeImpact($typeId);
        return $this->dispatchLifecycleOperation(
            'property_type',
            $typeId,
            [
                'before' => $beforeTypeData,
                'after' => $afterTypeData,
                'bump_schema_version' => $this->propertyTypeSchemaChanged($beforeTypeData, $afterTypeData) ? 1 : 0,
            ],
            $impact,
            $options,
            function () use ($typeId, $beforeTypeData, $afterTypeData): array {
                $result = $this->rebuildPropertyType($typeId, $beforeTypeData, $afterTypeData);
                if (empty($result['errors']) && $this->propertyTypeSchemaChanged($beforeTypeData, $afterTypeData)) {
                    $result['schema_version'] = $this->bumpSchemaVersion(Constants::PROPERTY_TYPES_TABLE, 'type_id', $typeId);
                }
                return $result;
            }
        );
    }

    public function dispatchPropertyRebuild(int $propertyId, array $beforePropertyData = [], array $afterPropertyData = [], array $options = []): array {
        $impact = $this->getPropertyImpact($propertyId);
        return $this->dispatchLifecycleOperation(
            'property',
            $propertyId,
            [
                'before' => $beforePropertyData,
                'after' => $afterPropertyData,
                'bump_schema_version' => $this->propertySchemaChanged($beforePropertyData, $afterPropertyData) ? 1 : 0,
            ],
            $impact,
            $options,
            function () use ($propertyId, $beforePropertyData, $afterPropertyData): array {
                $result = $this->rebuildProperty($propertyId, $beforePropertyData, $afterPropertyData);
                if (empty($result['errors']) && $this->propertySchemaChanged($beforePropertyData, $afterPropertyData)) {
                    $result['schema_version'] = $this->bumpSchemaVersion(Constants::PROPERTIES_TABLE, 'property_id', $propertyId);
                }
                return $result;
            }
        );
    }

    public function dispatchPropertySetSync(int $setId, array $addedPropertyIds, array $deletedPropertyIds, array $options = []): array {
        $impact = $this->getPropertySetImpact($setId);
        return $this->dispatchLifecycleOperation(
            'property_set',
            $setId,
            [
                'added_property_ids' => array_values(array_map('intval', $addedPropertyIds)),
                'deleted_property_ids' => array_values(array_map('intval', $deletedPropertyIds)),
            ],
            $impact,
            $options,
            fn(): array => $this->syncPropertySetChange($setId, $addedPropertyIds, $deletedPropertyIds)
        );
    }

    public function dispatchCategoryTypeSync(int $typeId, array $setIds, array $allTypeIds, array $options = []): array {
        $impact = $this->getCategoryTypeImpact($typeId);
        return $this->dispatchLifecycleOperation(
            'category_type',
            $typeId,
            [
                'set_ids' => array_values(array_map('intval', $setIds)),
                'all_type_ids' => array_values(array_map('intval', $allTypeIds)),
            ],
            $impact,
            $options,
            fn(): array => $this->syncCategoryTypeChange($typeId, $setIds, $allTypeIds)
        );
    }

    public function getLifecycleJobsData(string $order = 'job_id DESC', ?string $where = null, int $start = 0, int $limit = 50): array {
        $this->ensureInfrastructure();
        $orderString = trim($order) !== '' ? $order : 'job_id DESC';
        $whereString = $where ? 'WHERE ' . $where : '';
        $rows = SafeMySQL::gi()->getAll(
            'SELECT * FROM ?n ' . $whereString . ' ORDER BY ' . $orderString . ' LIMIT ?i, ?i',
            Constants::PROPERTY_LIFECYCLE_JOBS_TABLE,
            $start,
            $limit
        );
        $total = (int) SafeMySQL::gi()->getOne(
            'SELECT COUNT(*) FROM ?n ' . $whereString,
            Constants::PROPERTY_LIFECYCLE_JOBS_TABLE
        );
        return [
            'data' => $rows,
            'total_count' => $total,
        ];
    }

    public function getLifecycleJob(int $jobId): ?array {
        $this->ensureInfrastructure();
        if ($jobId <= 0) {
            return null;
        }
        $job = SafeMySQL::gi()->getRow(
            'SELECT * FROM ?n WHERE job_id = ?i',
            Constants::PROPERTY_LIFECYCLE_JOBS_TABLE,
            $jobId
        );
        return $job ?: null;
    }

    public function getLifecycleJobsSummary(int $staleMinutes = 30): array {
        $this->ensureInfrastructure();
        $summary = [
            'total' => 0,
            'queued' => 0,
            'running' => 0,
            'completed' => 0,
            'failed' => 0,
            'cancelled' => 0,
            'stale_running' => 0,
            'oldest_queued_at' => '',
            'last_finished_at' => '',
        ];

        $rows = SafeMySQL::gi()->getAll(
            'SELECT status, COUNT(*) AS total_count FROM ?n GROUP BY status',
            Constants::PROPERTY_LIFECYCLE_JOBS_TABLE
        );
        foreach ($rows as $row) {
            $status = (string) ($row['status'] ?? '');
            $count = (int) ($row['total_count'] ?? 0);
            if ($status !== '' && array_key_exists($status, $summary)) {
                $summary[$status] = $count;
                $summary['total'] += $count;
            }
        }

        $staleMinutes = max(1, $staleMinutes);
        $summary['stale_running'] = (int) SafeMySQL::gi()->getOne(
            "SELECT COUNT(*) FROM ?n WHERE status = 'running' AND started_at < DATE_SUB(NOW(), INTERVAL ?i MINUTE)
               AND finished_at IS NULL AND IS_FREE_LOCK(CONCAT('property_lifecycle:', scope, ':', target_id)) = 1",
            Constants::PROPERTY_LIFECYCLE_JOBS_TABLE,
            $staleMinutes
        );
        $summary['oldest_queued_at'] = (string) (SafeMySQL::gi()->getOne(
            "SELECT MIN(created_at) FROM ?n WHERE status = 'queued'",
            Constants::PROPERTY_LIFECYCLE_JOBS_TABLE
        ) ?: '');
        $summary['last_finished_at'] = (string) (SafeMySQL::gi()->getOne(
            "SELECT finished_at FROM ?n WHERE status IN ('completed', 'failed', 'cancelled') AND finished_at IS NOT NULL ORDER BY finished_at DESC LIMIT 1",
            Constants::PROPERTY_LIFECYCLE_JOBS_TABLE
        ) ?: '');

        return $summary;
    }

    public function recoverStaleRunningJobs(int $staleMinutes = 30): array {
        $this->ensureInfrastructure();
        $staleMinutes = max(1, $staleMinutes);
        $db = SafeMySQL::gi();
        $staleCondition = "status = 'running' AND started_at < DATE_SUB(NOW(), INTERVAL ?i MINUTE)
            AND finished_at IS NULL AND IS_FREE_LOCK(CONCAT('property_lifecycle:', scope, ':', target_id)) = 1";
        $candidates = $db->getCol(
            "SELECT job_id FROM ?n WHERE $staleCondition ORDER BY started_at ASC",
            Constants::PROPERTY_LIFECYCLE_JOBS_TABLE,
            $staleMinutes
        );
        $jobIds = [];
        $message = 'Recovered stale running job on ' . date('Y-m-d H:i:s');
        foreach ($candidates as $jobId) {
            $db->query(
                "UPDATE ?n SET status = 'queued', started_at = NULL, processed_steps = 0, progress_percent = 0,
                    error_message = CONCAT_WS('\n', NULLIF(error_message, ''), ?s)
                 WHERE job_id = ?i AND $staleCondition",
                Constants::PROPERTY_LIFECYCLE_JOBS_TABLE,
                $message,
                $jobId,
                $staleMinutes
            );
            if ($db->affectedRows() === 1) {
                $jobIds[] = (int) $jobId;
            }
        }

        if ($jobIds === []) {
            return [
                'success' => true,
                'status' => 'noop',
                'recovered_count' => 0,
                'job_ids' => [],
            ];
        }

        Logger::warning('property_lifecycle', 'Выполнено восстановление зависших lifecycle jobs', [
            'job_ids' => $jobIds,
            'stale_minutes' => $staleMinutes,
        ], [
            'initiator' => __METHOD__,
            'details' => 'Recovered stale lifecycle jobs',
            'include_trace' => false,
        ]);

        return [
            'success' => true,
            'status' => 'requeued',
            'recovered_count' => count($jobIds),
            'job_ids' => $jobIds,
        ];
    }

    public function runNextQueuedLifecycleJob(): array {
        $this->ensureInfrastructure();
        $jobId = (int) SafeMySQL::gi()->getOne(
            "SELECT j.job_id FROM ?n j WHERE j.status = 'queued'
             AND IS_FREE_LOCK(CONCAT('property_lifecycle:', j.scope, ':', j.target_id)) = 1
             AND (j.scope NOT IN ('property', 'property_type') OR NOT EXISTS (
                 SELECT 1 FROM ?n prev WHERE prev.scope = j.scope AND prev.target_id = j.target_id
                 AND prev.job_id < j.job_id AND prev.status IN ('queued', 'running', 'failed')
             )) ORDER BY j.priority ASC, j.job_id ASC LIMIT 1",
            Constants::PROPERTY_LIFECYCLE_JOBS_TABLE,
            Constants::PROPERTY_LIFECYCLE_JOBS_TABLE
        );
        if ($jobId <= 0) {
            $waiting = SafeMySQL::gi()->getRow(
                "SELECT job_id, scope, target_id FROM ?n WHERE status = 'queued' ORDER BY priority, job_id LIMIT 1",
                Constants::PROPERTY_LIFECYCLE_JOBS_TABLE
            );
            if ($waiting) {
                $previousJob = $this->pendingSchemaJob($waiting['scope'], (int) $waiting['target_id'], (int) $waiting['job_id']);
                $previous = $previousJob ? $this->getLifecycleJob($previousJob) : null;
                if (($previous['status'] ?? '') === 'failed') {
                    return ['job_id' => (int) $waiting['job_id'], 'status' => 'blocked', 'success' => false,
                        'errors' => ['pending_lifecycle_job_' . $previousJob], 'message' => 'Retry failed lifecycle job #' . $previousJob];
                }
                return ['job_id' => (int) $waiting['job_id'], 'status' => 'waiting', 'success' => true,
                    'message' => 'Lifecycle queue is waiting for an active worker.'];
            }
            return [
                'success' => false,
                'status' => 'empty',
                'message' => 'No queued lifecycle jobs found.',
            ];
        }
        return $this->runLifecycleJob($jobId, false);
    }

    public function runLifecycleJob(int $jobId, bool $retryFailed = true): array {
        $this->ensureInfrastructure();
        $job = $this->getLifecycleJob($jobId);
        if (!$job) {
            return [
                'success' => false,
                'status' => 'not_found',
                'errors' => ['job_not_found'],
            ];
        }

        $scope = (string) ($job['scope'] ?? '');
        $targetId = (int) ($job['target_id'] ?? 0);
        return $this->withLifecycleLock($scope, $targetId, function () use ($jobId, $job, $scope, $targetId, $retryFailed): array {
            $db = SafeMySQL::gi();
            if (in_array($job['status'], ['queued', 'failed'], true)) {
                $previousJob = $this->pendingSchemaJob($scope, $targetId, $jobId);
                if ($previousJob) {
                    return ['job_id' => $jobId, 'status' => 'blocked', 'success' => false,
                        'errors' => ['pending_lifecycle_job_' . $previousJob]];
                }
            }
            $db->query(
                "UPDATE ?n SET status = 'running', started_at = NOW(), finished_at = NULL, result_json = NULL,
                    error_message = NULL, processed_steps = 0, progress_percent = 0
                 WHERE job_id = ?i AND status IN (?a)",
                Constants::PROPERTY_LIFECYCLE_JOBS_TABLE,
                $jobId,
                $retryFailed ? ['queued', 'failed'] : ['queued']
            );
            if ($db->affectedRows() !== 1) {
                $current = $this->getLifecycleJob($jobId);
                $state = $current['status'] ?? 'not_found';
                return ['job_id' => $jobId, 'status' => $state, 'success' => $state === 'completed',
                    'errors' => $state === 'completed' ? [] : ['job_not_runnable']];
            }

            try {
                $payload = json_decode((string) $job['payload_json'], true, 512, JSON_THROW_ON_ERROR);
                if (!is_array($payload)) {
                    throw new \UnexpectedValueException('Invalid lifecycle payload.');
                }
                $result = $this->runInTransaction(function () use ($db, $jobId, $scope, $targetId, $payload): array {
                    $result = match ($scope) {
                        'property_type' => $this->rebuildPropertyType(
                            $targetId,
                            is_array($payload['before'] ?? null) ? $payload['before'] : [],
                            is_array($payload['after'] ?? null) ? $payload['after'] : []
                        ),
                        'property' => $this->rebuildProperty(
                            $targetId,
                            is_array($payload['before'] ?? null) ? $payload['before'] : [],
                            is_array($payload['after'] ?? null) ? $payload['after'] : []
                        ),
                        'property_set' => $this->syncPropertySetChange(
                            $targetId,
                            is_array($payload['added_property_ids'] ?? null) ? array_map('intval', $payload['added_property_ids']) : [],
                            is_array($payload['deleted_property_ids'] ?? null) ? array_map('intval', $payload['deleted_property_ids']) : []
                        ),
                        'category_type' => $this->syncCategoryTypeChange(
                            $targetId,
                            is_array($payload['set_ids'] ?? null) ? array_map('intval', $payload['set_ids']) : [],
                            is_array($payload['all_type_ids'] ?? null) ? array_map('intval', $payload['all_type_ids']) : []
                        ),
                        default => ['scope' => $scope, 'errors' => ['unknown_scope']],
                    };

                    if (!empty($result['errors'])) {
                        return $result;
                    }
                    if (!empty($payload['bump_schema_version'])) {
                        if ($scope === 'property_type') {
                            $result['schema_version'] = $this->bumpSchemaVersion(Constants::PROPERTY_TYPES_TABLE, 'type_id', $targetId);
                        } elseif ($scope === 'property') {
                            $result['schema_version'] = $this->bumpSchemaVersion(Constants::PROPERTIES_TABLE, 'property_id', $targetId);
                        }
                    }

                    $db->query(
                        "UPDATE ?n SET status = 'completed', processed_steps = total_steps, progress_percent = 100.00, finished_at = NOW(), result_json = ?s WHERE job_id = ?i",
                        Constants::PROPERTY_LIFECYCLE_JOBS_TABLE,
                        json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                        $jobId
                    );
                    return $result;
                });
                if (empty($result['errors'])) {
                    return array_merge($result, ['job_id' => $jobId, 'status' => 'completed', 'success' => true]);
                }
            } catch (\Throwable $e) {
                $result = ['scope' => $scope, 'errors' => [$e->getMessage()]];
            }
            $db->query(
                "UPDATE ?n SET status = 'failed', finished_at = NOW(), error_message = ?s WHERE job_id = ?i",
                Constants::PROPERTY_LIFECYCLE_JOBS_TABLE,
                implode(', ', $result['errors']),
                $jobId
            );
            return array_merge($result, ['job_id' => $jobId, 'status' => 'failed', 'success' => false]);
        });
    }

    public function getPropertyTypeImpact(int $typeId): array {
        $impact = [
            'type_id' => $typeId,
            'properties_count' => 0,
            'sets_count' => 0,
            'values_count' => 0,
            'categories_count' => 0,
            'pages_count' => 0,
            'users_count' => 0,
        ];

        if ($typeId <= 0) {
            return Hook::filter('collectPropertyTypeLifecycleImpact', $impact, $typeId);
        }

        $propertyIds = $this->getPropertyIdsByType($typeId);
        if (!empty($propertyIds)) {
            $impact['properties_count'] = count($propertyIds);
            $impact['sets_count'] = (int) SafeMySQL::gi()->getOne(
                'SELECT COUNT(DISTINCT set_id) FROM ?n WHERE property_id IN (?a)',
                Constants::PROPERTY_SET_TO_PROPERTIES_TABLE,
                $propertyIds
            );
            $counts = SafeMySQL::gi()->getRow(
                "SELECT COUNT(*) AS values_count,
                    COUNT(DISTINCT IF(entity_type = 'category', entity_id, NULL)) AS categories_count,
                    COUNT(DISTINCT IF(entity_type = 'page', entity_id, NULL)) AS pages_count,
                    COUNT(DISTINCT IF(entity_type = 'user', entity_id, NULL)) AS users_count
                 FROM ?n WHERE property_id IN (?a)",
                Constants::PROPERTY_VALUES_TABLE,
                $propertyIds
            );
            $impact = array_replace($impact, array_map('intval', $counts));
        }

        return Hook::filter('collectPropertyTypeLifecycleImpact', $impact, $typeId);
    }

    public function getPropertyImpact(int $propertyId): array {
        $impact = [
            'property_id' => $propertyId,
            'sets_count' => 0,
            'values_count' => 0,
            'categories_count' => 0,
            'pages_count' => 0,
        ];

        if ($propertyId <= 0) {
            return Hook::filter('collectPropertyLifecycleImpact', $impact, $propertyId);
        }

        $impact['sets_count'] = (int) SafeMySQL::gi()->getOne(
            'SELECT COUNT(DISTINCT set_id) FROM ?n WHERE property_id = ?i',
            Constants::PROPERTY_SET_TO_PROPERTIES_TABLE,
            $propertyId
        );
        $impact['values_count'] = (int) SafeMySQL::gi()->getOne(
            'SELECT COUNT(*) FROM ?n WHERE property_id = ?i',
            Constants::PROPERTY_VALUES_TABLE,
            $propertyId
        );
        $impact['categories_count'] = (int) SafeMySQL::gi()->getOne(
            "SELECT COUNT(DISTINCT entity_id) FROM ?n WHERE property_id = ?i AND entity_type = 'category'",
            Constants::PROPERTY_VALUES_TABLE,
            $propertyId
        );
        $impact['pages_count'] = (int) SafeMySQL::gi()->getOne(
            "SELECT COUNT(DISTINCT entity_id) FROM ?n WHERE property_id = ?i AND entity_type = 'page'",
            Constants::PROPERTY_VALUES_TABLE,
            $propertyId
        );

        return Hook::filter('collectPropertyLifecycleImpact', $impact, $propertyId);
    }

    public function getPropertySetImpact(int $setId): array {
        $impact = [
            'set_id' => $setId,
            'properties_count' => 0,
            'category_types_count' => 0,
            'categories_count' => 0,
            'pages_count' => 0,
        ];

        if ($setId <= 0) {
            return Hook::filter('collectPropertySetLifecycleImpact', $impact, $setId);
        }

        $impact['properties_count'] = (int) SafeMySQL::gi()->getOne(
            'SELECT COUNT(*) FROM ?n WHERE set_id = ?i',
            Constants::PROPERTY_SET_TO_PROPERTIES_TABLE,
            $setId
        );

        $objectModelCategoriesTypes = SysClass::getModelObject('admin', 'm_categories_types');
        $objectModelCategories = SysClass::getModelObject('admin', 'm_categories');
        if ($objectModelCategoriesTypes && $objectModelCategories) {
            $categoryTypeIds = $objectModelCategoriesTypes->getCategoryTypeIdsBySet($setId);
            $impact['category_types_count'] = count($categoryTypeIds);
            if ($categoryTypeIds) {
                $categoryIds = $objectModelCategoriesTypes->getAllCategoriesByType($categoryTypeIds, null);
                $impact['categories_count'] = count($categoryIds);
                if ($categoryIds) {
                    $impact['pages_count'] = count($objectModelCategories->getCategoryPages($categoryIds, null));
                }
            }
        }

        return Hook::filter('collectPropertySetLifecycleImpact', $impact, $setId);
    }

    public function getCategoryTypeImpact(int $typeId): array {
        $impact = [
            'type_id' => $typeId,
            'descendants_count' => 0,
            'sets_count' => 0,
            'categories_count' => 0,
            'pages_count' => 0,
        ];

        if ($typeId <= 0) {
            return Hook::filter('collectCategoryTypeLifecycleImpact', $impact, $typeId);
        }

        $objectModelCategoriesTypes = SysClass::getModelObject('admin', 'm_categories_types');
        $objectModelCategories = SysClass::getModelObject('admin', 'm_categories');
        if (!$objectModelCategoriesTypes || !$objectModelCategories) {
            return Hook::filter('collectCategoryTypeLifecycleImpact', $impact, $typeId);
        }

        $allTypeIds = $objectModelCategoriesTypes->getAllTypeChildrensIds($typeId);
        $allTypeIds[] = $typeId;
        $allTypeIds = array_values(array_unique(array_map('intval', $allTypeIds)));
        $impact['descendants_count'] = max(count($allTypeIds) - 1, 0);
        $impact['sets_count'] = count($objectModelCategoriesTypes->getCategoriesTypeSetsData($typeId));

        $categoryIds = $objectModelCategoriesTypes->getAllCategoriesByType($allTypeIds, null);
        $impact['categories_count'] = count($categoryIds);
        if (!empty($categoryIds)) {
            $impact['pages_count'] = count($objectModelCategories->getCategoryPages($categoryIds, null));
        }

        return Hook::filter('collectCategoryTypeLifecycleImpact', $impact, $typeId);
    }

    private function dispatchLifecycleOperation(
        string $scope,
        int $targetId,
        array $payload,
        array $impact,
        array $options,
        callable $runner
    ): array {
        $this->ensureInfrastructure();

        $intercepted = Hook::until(
            'beforePropertyLifecycleDispatch',
            null,
            $scope,
            $targetId,
            $impact,
            $options,
            $payload
        );
        if (is_array($intercepted)) {
            return $intercepted;
        }

        $strategy = $this->buildDispatchStrategy($scope, $targetId, $impact, $options, $payload);
        $estimatedSteps = $this->estimateLifecycleSteps($scope, $impact);

        if (!empty($options['dry_run'])) {
            return [
                'scope' => $scope,
                'target_id' => $targetId,
                'status' => 'preview',
                'dry_run' => true,
                'impact' => $impact,
                'strategy' => $strategy,
                'estimated_steps' => $estimatedSteps,
            ];
        }

        $result = [];
        if (($strategy['mode'] ?? 'sync') !== 'queue') {
            $result = $this->withLifecycleLock($scope, $targetId, function () use ($scope, $targetId, $runner, $strategy): array {
                if ($this->pendingSchemaJob($scope, $targetId)) {
                    return ['status' => 'pending_predecessor'];
                }
                return !empty($strategy['wrap_transaction']) ? $this->runInTransaction($runner) : $runner();
            }, (int) ($strategy['lock_timeout'] ?? 0));
            if (in_array($result['status'] ?? '', ['locked', 'pending_predecessor'], true)) {
                $strategy['mode'] = 'queue';
                $strategy['reason'] = $result['status'];
            }
        }
        if (($strategy['mode'] ?? 'sync') === 'queue') {
            $jobId = $this->createLifecycleJob($scope, $targetId, $payload, $impact, $strategy, $options, $estimatedSteps);
            return [
                'scope' => $scope,
                'target_id' => $targetId,
                'status' => 'queued',
                'queued' => true,
                'success' => true,
                'job_id' => $jobId,
                'impact' => $impact,
                'strategy' => $strategy,
                'estimated_steps' => $estimatedSteps,
            ];
        }

        $result['impact'] ??= $impact;
        $result['strategy'] = $strategy;
        $result['estimated_steps'] = $estimatedSteps;
        $result['status'] ??= empty($result['errors']) ? 'completed' : 'failed';
        $result['success'] = !empty($result['errors']) ? false : (($result['success'] ?? true) !== false);

        return $result;
    }

    private function buildDispatchStrategy(
        string $scope,
        int $targetId,
        array $impact,
        array $options = [],
        array $payload = []
    ): array {
        $entitiesCount = (int) ($impact['categories_count'] ?? 0) + (int) ($impact['pages_count'] ?? 0);
        $thresholds = [
            'values_count' => 2000,
            'entities_count' => 500,
            'properties_count' => 150,
            'descendants_count' => 150,
        ];
        $mode = 'sync';
        $reason = 'below_threshold';

        if (!empty($options['force_async'])) {
            $mode = 'queue';
            $reason = 'force_async';
        } elseif (!empty($options['force_sync'])) {
            $mode = 'sync';
            $reason = 'force_sync';
        } elseif (
            (int) ($impact['values_count'] ?? 0) >= $thresholds['values_count']
            || $entitiesCount >= $thresholds['entities_count']
            || (int) ($impact['properties_count'] ?? 0) >= $thresholds['properties_count']
            || (int) ($impact['descendants_count'] ?? 0) >= $thresholds['descendants_count']
        ) {
            $mode = 'queue';
            $reason = 'impact_threshold';
        }

        $strategy = [
            'mode' => $mode,
            'reason' => $reason,
            'wrap_transaction' => $mode === 'sync',
            'lock_timeout' => $mode === 'sync' ? 0 : 1,
            'priority' => $mode === 'queue' ? 3 : 5,
        ];

        return Hook::filter(
            'propertyLifecycleDispatchStrategy',
            $strategy,
            $scope,
            $targetId,
            $impact,
            $options,
            $payload
        );
    }

    private function estimateLifecycleSteps(string $scope, array $impact): int {
        $steps = match ($scope) {
            'property_type' => (int) ($impact['properties_count'] ?? 0) + (int) ($impact['values_count'] ?? 0),
            'property' => 1 + (int) ($impact['values_count'] ?? 0),
            'property_set' => (int) ($impact['categories_count'] ?? 0) + (int) ($impact['pages_count'] ?? 0),
            'category_type' => (int) ($impact['categories_count'] ?? 0) + (int) ($impact['pages_count'] ?? 0) + (int) ($impact['descendants_count'] ?? 0),
            default => 0,
        };

        return max(1, $steps);
    }

    private function createLifecycleJob(
        string $scope,
        int $targetId,
        array $payload,
        array $impact,
        array $strategy,
        array $options,
        int $estimatedSteps
    ): int {
        $lockKey = 'property_lifecycle:' . $scope . ':' . $targetId;
        SafeMySQL::gi()->query(
            'INSERT INTO ?n SET ?u',
            Constants::PROPERTY_LIFECYCLE_JOBS_TABLE,
            [
                'scope' => $scope,
                'target_id' => $targetId,
                'status' => 'queued',
                'requested_by' => (int) ($options['requested_by'] ?? 0) ?: null,
                'dry_run' => !empty($options['dry_run']) ? 1 : 0,
                'is_async' => 1,
                'priority' => (int) ($strategy['priority'] ?? 5),
                'total_steps' => $estimatedSteps,
                'processed_steps' => 0,
                'progress_percent' => 0,
                'cursor_json' => json_encode([], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'payload_json' => json_encode(array_merge($payload, ['impact' => $impact]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                'result_json' => null,
                'lock_key' => $lockKey,
            ]
        );

        return (int) SafeMySQL::gi()->insertId();
    }

    private function withLifecycleLock(string $scope, int $targetId, callable $callback, int $timeout = 0): array {
        $lockName = substr('property_lifecycle:' . $scope . ':' . $targetId, 0, 191);
        $acquired = (int) SafeMySQL::gi()->getOne('SELECT GET_LOCK(?s, ?i)', $lockName, max(0, $timeout));
        if ($acquired !== 1) {
            return [
                'scope' => $scope,
                'status' => 'locked',
                'success' => false,
                'errors' => ['lifecycle_locked'],
            ];
        }

        try {
            $result = $callback();
            if (!is_array($result)) {
                $result = [
                    'scope' => $scope,
                    'status' => 'completed',
                    'success' => true,
                ];
            }
            return $result;
        } finally {
            SafeMySQL::gi()->getOne('SELECT RELEASE_LOCK(?s)', $lockName);
        }
    }

    private function runInTransaction(callable $callback): array {
        $db = SafeMySQL::gi();
        $nested = (bool) $db->getOne('SELECT @@session.in_transaction');
        $savepoint = uniqid('ee_lifecycle_');
        if ($nested) {
            $db->query('SAVEPOINT ?n', $savepoint);
        } else {
            $db->query('START TRANSACTION');
        }
        try {
            $result = $callback();
        } finally {
            $success = isset($result) && empty($result['errors']);
            if ($nested) {
                if (!$success) {
                    $db->query('ROLLBACK TO SAVEPOINT ?n', $savepoint);
                }
                $db->query('RELEASE SAVEPOINT ?n', $savepoint);
            } else {
                $db->query($success ? 'COMMIT' : 'ROLLBACK');
            }
        }
        return $result;
    }

    private function pendingSchemaJob(string $scope, int $targetId, int $beforeJobId = 0): int {
        if (!in_array($scope, ['property', 'property_type'], true)) {
            return 0;
        }
        return (int) SafeMySQL::gi()->getOne(
            "SELECT MIN(job_id) FROM ?n WHERE scope = ?s AND target_id = ?i AND status IN ('queued', 'running', 'failed')
             AND (?i = 0 OR job_id < ?i)",
            Constants::PROPERTY_LIFECYCLE_JOBS_TABLE, $scope, $targetId, $beforeJobId, $beforeJobId
        );
    }

    public function propertyTypeSchemaChanged(array $beforeTypeData, array $afterTypeData): bool {
        return !PropertyFieldContract::sameStoredValue(
            PropertyFieldContract::decodeFieldList($beforeTypeData['fields'] ?? []),
            PropertyFieldContract::decodeFieldList($afterTypeData['fields'] ?? [])
        );
    }

    public function propertySchemaChanged(array $beforePropertyData, array $afterPropertyData): bool {
        if ((int) ($beforePropertyData['type_id'] ?? 0) !== (int) ($afterPropertyData['type_id'] ?? 0)
            || (string) ($beforePropertyData['entity_type'] ?? '') !== (string) ($afterPropertyData['entity_type'] ?? '')
            || (int) ($beforePropertyData['is_multiple'] ?? 0) !== (int) ($afterPropertyData['is_multiple'] ?? 0)
            || (int) ($beforePropertyData['is_required'] ?? 0) !== (int) ($afterPropertyData['is_required'] ?? 0)) {
            return true;
        }
        if (PropertyFieldContract::sameStoredValue(
            PropertyFieldContract::decodeFieldList($beforePropertyData['default_values'] ?? []),
            PropertyFieldContract::decodeFieldList($afterPropertyData['default_values'] ?? [])
        )) {
            return false;
        }
        $defaults = static fn(array $row): array => PropertyFieldContract::normalizeDefaultFieldsForStorage(
            $row['default_values'] ?? [], $row['fields'] ?? [], $row, $row['default_values'] ?? []
        );
        return !PropertyFieldContract::sameStoredValue($defaults($beforePropertyData), $defaults($afterPropertyData));
    }

    private function bumpSchemaVersion(string $table, string $idField, int $id): int {
        if ($id <= 0) {
            return 0;
        }
        SafeMySQL::gi()->query(
            'UPDATE ?n SET schema_version = schema_version + 1 WHERE ?n = ?i',
            $table,
            $idField,
            $id
        );
        return (int) SafeMySQL::gi()->getOne(
            'SELECT schema_version FROM ?n WHERE ?n = ?i',
            $table,
            $idField,
            $id
        );
    }

    private function ensureInfrastructure(): void {
        if ($this->infrastructureReady) {
            return;
        }
        $requiredTables = [
            Constants::PROPERTY_TYPES_TABLE,
            Constants::PROPERTIES_TABLE,
            Constants::PROPERTY_VALUES_TABLE,
            Constants::PROPERTY_LIFECYCLE_JOBS_TABLE,
        ];
        foreach ($requiredTables as $table) {
            if (!$this->tableExists($table)) {
                throw new \RuntimeException('Lifecycle infrastructure is not installed. Missing table: ' . $table);
            }
        }
        if (!$this->tableHasColumn(Constants::PROPERTY_TYPES_TABLE, 'schema_version')) {
            throw new \RuntimeException('Lifecycle infrastructure is not installed. Missing column: ' . Constants::PROPERTY_TYPES_TABLE . '.schema_version');
        }
        if (!$this->tableHasColumn(Constants::PROPERTIES_TABLE, 'schema_version')) {
            throw new \RuntimeException('Lifecycle infrastructure is not installed. Missing column: ' . Constants::PROPERTIES_TABLE . '.schema_version');
        }
        $this->infrastructureReady = true;
    }

    private function tableHasColumn(string $table, string $column): bool {
        $columnName = SafeMySQL::gi()->getOne(
            'SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?s AND COLUMN_NAME = ?s LIMIT 1',
            $table,
            $column
        );
        return is_string($columnName) && $columnName !== '';
    }

    private function tableExists(string $table): bool {
        $tableName = SafeMySQL::gi()->getOne(
            'SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?s LIMIT 1',
            $table
        );
        return is_string($tableName) && $tableName !== '';
    }

    public function rebuildPropertyType(int $typeId, array $beforeTypeData = [], array $afterTypeData = []): array {
        $result = [
            'scope' => 'property_type',
            'type_id' => $typeId,
            'properties_updated' => 0,
            'property_values_updated' => 0,
            'errors' => [],
            'impact' => $this->getPropertyTypeImpact($typeId),
        ];

        $beforeFields = PropertyFieldContract::decodeFieldList($beforeTypeData['fields'] ?? []);
        $afterFields = $this->getTypeFields($typeId);
        if ($typeId <= 0 || empty($afterFields) || $beforeFields === $afterFields) {
            return $result;
        }

        $config = $this->applyRuntimeConfig('property_type', [
            'type_id' => $typeId,
            'impact' => $result['impact'],
        ]);
        Hook::run('beforePropertyTypeLifecycleRebuild', $typeId, $beforeTypeData, $afterTypeData, $result);

        $db = SafeMySQL::gi();
        $chunk = $config['chunk_size'];
        $lastPropertyId = 0;
        do {
            $properties = $db->getAll(
                'SELECT property_id, name, default_values, is_multiple, is_required FROM ?n
                 WHERE type_id = ?i AND property_id > ?i ORDER BY property_id LIMIT ?i FOR UPDATE',
                Constants::PROPERTIES_TABLE, $typeId, $lastPropertyId, $chunk
            );
            $schemas = [];
            foreach ($properties as $property) {
                $lastPropertyId = (int) $property['property_id'];
                $rawDefaults = PropertyFieldContract::decodeFieldList($property['default_values']);
                $oldDefaults = PropertyFieldContract::normalizeDefaultFieldsForStorage($rawDefaults, $beforeFields, $property, $rawDefaults);
                $identified = PropertyFieldContract::identifyStoredFields($rawDefaults, $oldDefaults);
                $sourceSlots = array_column($oldDefaults, 'type_uid', 'uid');
                foreach ($identified as &$field) {
                    if (isset($sourceSlots[$field['uid'] ?? ''])) {
                        $field['type_uid'] = $sourceSlots[$field['uid']];
                    }
                }
                unset($field);
                foreach ($afterTypeData['optional_added_fields'] ?? [] as $uid => $field) {
                    $identified[] = $afterTypeData['added_defaults_by_property'][$lastPropertyId][$uid] ?? $field;
                }
                $newDefaults = PropertyFieldContract::normalizeDefaultFieldsForStorage($identified, $afterFields, $property, $identified);
                $schemas[$lastPropertyId] = [$oldDefaults, $newDefaults];
                if (!PropertyFieldContract::sameStoredValue($newDefaults, $rawDefaults)) {
                    $db->query('UPDATE ?n SET default_values = ?s WHERE property_id = ?i', Constants::PROPERTIES_TABLE,
                        json_encode($newDefaults, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $lastPropertyId);
                    $result['properties_updated']++;
                }
            }
            $result['property_values_updated'] += $this->rebuildValueRows($schemas, $chunk);
        } while (count($properties) === $chunk);

        Hook::run('afterPropertyTypeLifecycleRebuild', $typeId, $beforeTypeData, $afterTypeData, $result);
        return $result;
    }

    public function rebuildProperty(int $propertyId, array $beforePropertyData = [], array $afterPropertyData = []): array {
        $result = [
            'scope' => 'property',
            'property_id' => $propertyId,
            'property_updated' => 0,
            'property_values_updated' => 0,
            'property_values_deleted' => 0,
            'property_values_inserted' => 0,
            'errors' => [],
            'impact' => $this->getPropertyImpact($propertyId),
        ];

        if ($propertyId <= 0) {
            return $result;
        }

        $objectModelProperties = SysClass::getModelObject('admin', 'm_properties');
        $objectModelCategoriesTypes = SysClass::getModelObject('admin', 'm_categories_types');
        $objectModelCategories = SysClass::getModelObject('admin', 'm_categories');
        if (!$objectModelProperties || !$objectModelCategoriesTypes || !$objectModelCategories) {
            $result['errors'][] = 'required_models_not_loaded';
            return $result;
        }

        $languageCode = (string) ($afterPropertyData['language_code'] ?? $beforePropertyData['language_code'] ?? ENV_DEF_LANG);
        $currentProperty = SafeMySQL::gi()->getRow(
            'SELECT * FROM ?n WHERE property_id = ?i AND language_code = ?s FOR UPDATE',
            Constants::PROPERTIES_TABLE, $propertyId, $languageCode
        );
        if (!$currentProperty) {
            $result['errors'][] = 'property_not_found';
            return $result;
        }

        $config = $this->applyRuntimeConfig('property', [
            'property_id' => $propertyId,
            'impact' => $result['impact'],
        ]);
        $beforeTypeFields = isset($beforePropertyData['fields'])
            ? PropertyFieldContract::decodeFieldList($beforePropertyData['fields'])
            : $this->getTypeFields((int) ($beforePropertyData['type_id'] ?? $currentProperty['type_id']));
        $afterTypeFields = $this->getTypeFields((int) $currentProperty['type_id']);
        $beforeTypeFields = !empty($beforeTypeFields) ? $beforeTypeFields : $afterTypeFields;
        $afterTypeFields = !empty($afterTypeFields) ? $afterTypeFields : $beforeTypeFields;
        $beforePropertyContext = array_merge($currentProperty, $beforePropertyData);
        $beforeDefaultValues = PropertyFieldContract::normalizeDefaultFieldsForStorage(
            $beforePropertyData['default_values'] ?? '[]',
            $beforeTypeFields,
            $beforePropertyContext,
            $beforePropertyData['default_values'] ?? []
        );
        $afterDefaultValues = PropertyFieldContract::normalizeDefaultFieldsForStorage(
            $currentProperty['default_values'],
            $afterTypeFields,
            $currentProperty,
            $currentProperty['default_values']
        );
        $schemaChanged = $beforeTypeFields !== $afterTypeFields;
        $defaultsChanged = !PropertyFieldContract::sameStoredValue($beforeDefaultValues, $afterDefaultValues);

        Hook::run('beforePropertyLifecycleRebuild', $propertyId, $beforePropertyData, $afterPropertyData, $result);

        if ($schemaChanged || $defaultsChanged) {
            if (!PropertyFieldContract::sameStoredValue(PropertyFieldContract::decodeFieldList($currentProperty['default_values']), $afterDefaultValues) && SafeMySQL::gi()->query(
                'UPDATE ?n SET default_values = ?s WHERE property_id = ?i',
                Constants::PROPERTIES_TABLE,
                json_encode($afterDefaultValues, JSON_UNESCAPED_UNICODE),
                $propertyId
            )) {
                $result['property_updated']++;
            }

            $result['property_values_updated'] = $this->rebuildValueRows(
                [$propertyId => [$beforeDefaultValues, $afterDefaultValues]], $config['chunk_size']
            );
        }

        $syncResult = $this->syncPropertyEntityAssignments($propertyId, (string) $currentProperty['entity_type'], [
            'objectModelProperties' => $objectModelProperties,
            'objectModelCategoriesTypes' => $objectModelCategoriesTypes,
            'objectModelCategories' => $objectModelCategories,
        ]);
        $result['property_values_deleted'] += $syncResult['deleted_values'];
        $result['property_values_inserted'] += $syncResult['inserted_values'];

        Hook::run('afterPropertyLifecycleRebuild', $propertyId, $beforePropertyData, $afterPropertyData, $result);
        return $result;
    }

    private function rebuildValueRows(array $schemas, int $chunk): int {
        if (!$schemas) {
            return 0;
        }
        $db = SafeMySQL::gi();
        $propertyIds = array_keys($schemas);
        $upperId = (int) $db->getOne(
            'SELECT value_id FROM ?n WHERE property_id IN (?a) ORDER BY value_id DESC LIMIT 1 FOR UPDATE',
            Constants::PROPERTY_VALUES_TABLE, $propertyIds
        );
        $lastId = 0;
        $updated = 0;
        do {
            $rows = $db->getAll(
                'SELECT value_id, property_id, property_values FROM ?n
                 WHERE property_id IN (?a) AND value_id > ?i AND value_id <= ?i ORDER BY value_id LIMIT ?i FOR UPDATE',
                Constants::PROPERTY_VALUES_TABLE, $propertyIds, $lastId, $upperId, $chunk
            );
            foreach ($rows as $row) {
                $lastId = (int) $row['value_id'];
                [$before, $after] = $schemas[$row['property_id']];
                $stored = PropertyFieldContract::decodeFieldList($row['property_values']);
                $rebuilt = PropertyFieldContract::rebuildStoredValues($stored, $before, $after);
                if (!PropertyFieldContract::sameStoredValue($stored, $rebuilt)) {
                    $db->query('UPDATE ?n SET property_values = ?s WHERE value_id = ?i', Constants::PROPERTY_VALUES_TABLE,
                        json_encode($rebuilt, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $lastId);
                    $updated++;
                }
            }
        } while ($lastId < $upperId && count($rows) === $chunk);
        return $updated;
    }

    public function syncPropertySetChange(int $setId, array $addedPropertyIds, array $deletedPropertyIds): array {
        $result = [
            'scope' => 'property_set',
            'set_id' => $setId,
            'added_property_ids' => array_values($addedPropertyIds),
            'deleted_property_ids' => array_values($deletedPropertyIds),
            'impact' => $this->getPropertySetImpact($setId),
        ];

        Hook::run('beforePropertySetLifecycleRebuild', $setId, $result);

        $objectModelProperties = SysClass::getModelObject('admin', 'm_properties');
        $objectModelCategories = SysClass::getModelObject('admin', 'm_categories');
        $objectModelCategoriesTypes = SysClass::getModelObject('admin', 'm_categories_types');
        if (!$objectModelProperties || !$objectModelCategories || !$objectModelCategoriesTypes) {
            $result['errors'][] = 'required_models_not_loaded';
            Hook::run('afterPropertySetLifecycleRebuild', $setId, $result);
            return $result;
        }

        $removedUserValues = $this->pruneRemovedSetUserValues($setId);
        $result['deleted_values'] = $removedUserValues;
        $typeIds = $objectModelCategoriesTypes->getCategoryTypeIdsBySet($setId);
        $allCategoriesIds = $typeIds ? $objectModelCategoriesTypes->getAllCategoriesByType($typeIds, null) : [];
        $allPages = $allCategoriesIds ? $objectModelCategories->getCategoryPages($allCategoriesIds, null) : [];
        $this->includeStoredOwners('set_id', $setId, $allCategoriesIds, $allPages);
        if (!$allCategoriesIds && !$allPages) {
            Hook::run('afterPropertySetLifecycleRebuild', $setId, $result);
            return $result;
        }

        $allRequiredSetIds = $typeIds ? $objectModelCategoriesTypes->getCategoriesTypeSetsData($typeIds) : [];
        $objects = [
            'objectModelProperties' => $objectModelProperties,
            'objectModelCategoriesTypes' => $objectModelCategoriesTypes,
            'objectModelCategories' => $objectModelCategories,
        ];

        $syncStats = updatePropertiesForAnEntity(
            $allCategoriesIds,
            $allPages,
            $allRequiredSetIds,
            $objects,
            $setId,
            $addedPropertyIds,
            $deletedPropertyIds
        );
        if (is_array($syncStats)) {
            $result = array_merge($result, $syncStats);
            $result['deleted_values'] = ($syncStats['deleted_values'] ?? 0) + $removedUserValues;
        }

        Hook::run('afterPropertySetLifecycleRebuild', $setId, $result);
        return $result;
    }

    public function syncCategoryTypeChange(int $typeId, array $setIds, array $allTypeIds): array {
        $result = [
            'scope' => 'category_type',
            'type_id' => $typeId,
            'set_ids' => array_values($setIds),
            'all_type_ids' => array_values($allTypeIds),
            'impact' => $this->getCategoryTypeImpact($typeId),
        ];

        Hook::run('beforeCategoryTypeLifecycleRebuild', $typeId, $result);

        $objectModelCategoriesTypes = SysClass::getModelObject('admin', 'm_categories_types');
        $objectModelCategories = SysClass::getModelObject('admin', 'm_categories');
        $objectModelProperties = SysClass::getModelObject('admin', 'm_properties');
        if (!$objectModelCategoriesTypes || !$objectModelCategories || !$objectModelProperties) {
            $result['errors'][] = 'required_models_not_loaded';
            Hook::run('afterCategoryTypeLifecycleRebuild', $typeId, $result);
            return $result;
        }

        $allTypeIds = array_merge([$typeId], $objectModelCategoriesTypes->getAllTypeChildrensIds($typeId));
        $setIds = $objectModelCategoriesTypes->getCategoriesTypeSetsData($allTypeIds);
        $result['all_type_ids'] = $allTypeIds;
        $result['set_ids'] = $setIds;
        $allCategoriesIds = $objectModelCategoriesTypes->getAllCategoriesByType($allTypeIds, null);
        $allPages = !empty($allCategoriesIds) ? $objectModelCategories->getCategoryPages($allCategoriesIds, null) : [];
        $objects = [
            'objectModelProperties' => $objectModelProperties,
            'objectModelCategoriesTypes' => $objectModelCategoriesTypes,
            'objectModelCategories' => $objectModelCategories,
        ];

        $syncStats = updatePropertiesForAnEntity(
            $allCategoriesIds,
            $allPages,
            $setIds,
            $objects
        );
        if (is_array($syncStats)) {
            $result = array_merge($result, $syncStats);
        }

        Hook::run('afterCategoryTypeLifecycleRebuild', $typeId, $result);
        return $result;
    }

    private function syncPropertyEntityAssignments(int $propertyId, string $entityType, array $models): array {
        $db = SafeMySQL::gi();
        $setIds = $db->getCol('SELECT set_id FROM ?n WHERE property_id = ?i', Constants::PROPERTY_SET_TO_PROPERTIES_TABLE, $propertyId);
        $categories = [];
        $pages = [];
        if ($entityType !== 'user') {
            $types = $models['objectModelCategoriesTypes'];
            $typeIds = [];
            foreach ($setIds as $setId) {
                foreach ($types->getCategoryTypeIdsBySet((int) $setId) as $typeId) {
                    $typeIds[$typeId] = true;
                }
            }
            if ($typeIds !== []) {
                $categoryIds = $types->getAllCategoriesByType(array_keys($typeIds), null);
                if ($entityType !== 'page') {
                    $categories = $categoryIds;
                }
                if ($entityType !== 'category' && $categoryIds !== []) {
                    $pages = $models['objectModelCategories']->getCategoryPages($categoryIds, null);
                }
            }
        }

        $this->includeStoredOwners('property_id', $propertyId, $categories, $pages);
        $result = updatePropertiesForAnEntity($categories, $pages, $setIds, $models, onlyPropertyId: $propertyId);
        if ($entityType !== 'all') {
            // Former owners can also have historical rows under a previous content language.
            $db->query('DELETE FROM ?n WHERE property_id = ?i AND entity_type <> ?s',
                Constants::PROPERTY_VALUES_TABLE, $propertyId, $entityType);
            $result['deleted_values'] += $db->affectedRows();
        }
        if ($entityType === 'all' || $entityType === 'user') {
            if ($db->getOne("SELECT 1 FROM ?n WHERE property_id = ?i AND entity_type = 'user' LIMIT 1", Constants::PROPERTY_VALUES_TABLE, $propertyId)) {
                $result['deleted_values'] += $this->pruneUnassignedUserPropertyValues($propertyId);
            }
        }
        return $result;
    }

    private function includeStoredOwners(string $idColumn, int $id, array &$categories, array &$pages): void {
        // A removed assignment may have been the last link to a page or category.
        $storedOwners = SafeMySQL::gi()->getAll(
            "SELECT DISTINCT entity_id, entity_type FROM ?n WHERE ?n = ?i AND entity_type IN ('page','category')",
            Constants::PROPERTY_VALUES_TABLE, $idColumn, $id
        );
        foreach ($storedOwners as $owner) {
            if ($owner['entity_type'] === 'page') {
                $pages[] = (int) $owner['entity_id'];
            } else {
                $categories[] = (int) $owner['entity_id'];
            }
        }
    }

    private function pruneRemovedSetUserValues(int $setId): int {
        $db = SafeMySQL::gi();
        $db->query(
            "DELETE v FROM ?n AS v
             LEFT JOIN ?n AS sp ON sp.set_id = v.set_id AND sp.property_id = v.property_id
             WHERE v.set_id = ?i AND v.entity_type = 'user' AND sp.property_id IS NULL",
            Constants::PROPERTY_VALUES_TABLE,
            Constants::PROPERTY_SET_TO_PROPERTIES_TABLE,
            $setId
        );
        return $db->affectedRows();
    }

    private function pruneUnassignedUserPropertyValues(int $propertyId): int {
        // User defaults are initialized when opening the profile. Reconcile only stored values.
        $db = SafeMySQL::gi();
        $db->query(
            "DELETE v FROM ?n AS v
             LEFT JOIN ?n AS u ON u.user_id = v.entity_id
             LEFT JOIN ?n AS rs ON rs.role_id = u.user_role AND rs.set_id = v.set_id
             LEFT JOIN ?n AS sp ON sp.set_id = v.set_id AND sp.property_id = v.property_id
             WHERE v.property_id = ?i AND v.entity_type = 'user'
               AND (rs.set_id IS NULL OR sp.property_id IS NULL)",
            Constants::PROPERTY_VALUES_TABLE,
            Constants::USERS_TABLE,
            Constants::USER_ROLE_TO_PROPERTY_SET_TABLE,
            Constants::PROPERTY_SET_TO_PROPERTIES_TABLE,
            $propertyId
        );
        return $db->affectedRows();
    }

    private function getPropertyIdsByType(int $typeId): array {
        if ($typeId <= 0) {
            return [];
        }
        return SafeMySQL::gi()->getCol(
            'SELECT property_id FROM ?n WHERE type_id = ?i',
            Constants::PROPERTIES_TABLE,
            $typeId
        );
    }

    private function getTypeFields(int $typeId): array {
        if ($typeId <= 0) {
            return [];
        }
        $fields = SafeMySQL::gi()->getOne(
            'SELECT fields FROM ?n WHERE type_id = ?i FOR UPDATE',
            Constants::PROPERTY_TYPES_TABLE,
            $typeId
        );
        return PropertyFieldContract::decodeFieldList($fields);
    }

    private function applyRuntimeConfig(string $scope, array $context = []): array {
        $config = [
            'chunk_size' => 200,
            'memory_limit' => '512M',
            'set_time_limit' => 0,
        ];

        $config = Hook::filter('propertyLifecycleRuntimeConfig', $config, $scope, $context);
        $config['chunk_size'] = max(1, (int) ($config['chunk_size'] ?? 200));

        if (!empty($config['memory_limit'])) {
            @ini_set('memory_limit', (string) $config['memory_limit']);
        }
        if (isset($config['set_time_limit'])) {
            @set_time_limit((int) $config['set_time_limit']);
        }

        return $config;
    }

    private function decodeFieldPayload(mixed $payload): array {
        if (is_string($payload)) {
            $decoded = json_decode($payload, true);
            if (is_array($decoded)) {
                $payload = $decoded;
            } elseif ($payload === '') {
                $payload = [];
            } else {
                $payload = [$payload];
            }
        }

        if (!is_array($payload)) {
            return [];
        }

        if (isset($payload['type']) || isset($payload['default']) || isset($payload['value']) || isset($payload['label'])) {
            return [$payload];
        }

        return array_values($payload);
    }

    private function normalizeFieldItem(array $sourceItem, array $fieldDefinition, bool $defaultMode, array $propertyData): array {
        $fieldType = strtolower(trim((string) ($fieldDefinition['type'] ?? 'text')));
        $fieldUid = trim((string) ($fieldDefinition['uid'] ?? ''));
        if ($fieldUid === '') {
            $fieldUid = 'legacy_0';
        }
        $valueKey = $defaultMode ? 'default' : 'value';
        $sourceValue = $sourceItem[$valueKey] ?? ($defaultMode ? ($sourceItem['value'] ?? '') : ($sourceItem['default'] ?? ''));
        $fallbackLabel = $propertyData['name'] ?? '';
        $label = $sourceItem['label'] ?? $fallbackLabel;
        $required = isset($sourceItem['required']) ? (int) !empty($sourceItem['required']) : (int) !empty($propertyData['is_required']);
        $multiple = isset($sourceItem['multiple']) ? (int) !empty($sourceItem['multiple']) : (int) !empty($propertyData['is_multiple']);
        $title = isset($sourceItem['title']) && is_scalar($sourceItem['title']) ? (string) $sourceItem['title'] : '';

        $normalized = [
            'uid' => $fieldUid,
            'type' => $fieldType,
            'label' => is_scalar($label) ? (string) $label : (string) $fallbackLabel,
            'title' => $title,
            $valueKey => '',
            'required' => $required,
            'multiple' => $multiple,
        ];

        if ($fieldType === 'select') {
            $choiceLabels = $this->extractChoiceLabels($label, $sourceValue, $fallbackLabel);
            $normalized[$valueKey] = $this->buildSelectValue($sourceValue, $choiceLabels);
            return $normalized;
        }

        if ($fieldType === 'checkbox' || $fieldType === 'radio') {
            $choiceLabels = $this->extractChoiceLabels($label, $sourceValue, $fallbackLabel);
            $selectedIndexes = $this->extractSelectedIndexes($sourceValue);
            if ($fieldType === 'radio' && count($selectedIndexes) > 1) {
                $selectedIndexes = [reset($selectedIndexes)];
            }
            $normalized['label'] = $choiceLabels;
            $normalized['title'] = $title !== '' ? $title : (string) $fallbackLabel;
            $normalized[$valueKey] = array_values($selectedIndexes);
            return $normalized;
        }

        if ($fieldType === 'file' || $fieldType === 'image') {
            $normalized[$valueKey] = $this->normalizeFileValue($sourceValue);
            return $normalized;
        }

        $normalized[$valueKey] = $this->normalizeScalarValue($sourceValue, $multiple);
        return $normalized;
    }

    private function extractChoiceLabels(mixed $label, mixed $sourceValue, string $fallbackLabel): array {
        if (is_array($label)) {
            $normalized = array_values(array_filter(array_map(static function ($item): string {
                return trim((string) $item);
            }, $label), static fn(string $item): bool => $item !== ''));
            if (!empty($normalized)) {
                return $normalized;
            }
        }

        if (is_string($sourceValue) && (str_contains($sourceValue, '{|}') || str_contains($sourceValue, '='))) {
            $labels = [];
            foreach (explode('{|}', html_entity_decode($sourceValue)) as $option) {
                if ($option === '') {
                    continue;
                }
                [$optionLabel] = array_pad(explode('=', $option, 2), 2, '');
                $optionLabel = trim((string) $optionLabel);
                if ($optionLabel !== '') {
                    $labels[] = $optionLabel;
                }
            }
            if (!empty($labels)) {
                return $labels;
            }
        }

        if (is_scalar($label) && trim((string) $label) !== '') {
            return [trim((string) $label)];
        }

        if (is_array($sourceValue)) {
            $labels = array_values(array_filter(array_map(static function ($item): string {
                return trim((string) $item);
            }, $sourceValue), static fn(string $item): bool => $item !== ''));
            if (!empty($labels)) {
                return $labels;
            }
        }

        return [trim((string) $fallbackLabel) !== '' ? trim((string) $fallbackLabel) : 'Value'];
    }

    private function buildSelectValue(mixed $sourceValue, array $choiceLabels): string {
        if (is_string($sourceValue) && (str_contains($sourceValue, '{|}') || str_contains($sourceValue, '='))) {
            return $sourceValue;
        }

        $selectedIndexes = $this->extractSelectedIndexes($sourceValue);
        $options = [];

        if (!empty($choiceLabels)) {
            foreach ($choiceLabels as $index => $choiceLabel) {
                $optionValue = $choiceLabel;
                $options[] = $choiceLabel . '=' . $optionValue . (isset($selectedIndexes[(string) $index]) ? '{*}' : '');
            }
            return implode('{|}', $options);
        }

        if (is_array($sourceValue)) {
            foreach ($sourceValue as $value) {
                $value = trim((string) $value);
                if ($value === '') {
                    continue;
                }
                $options[] = $value . '=' . $value . '{*}';
            }
            return implode('{|}', $options);
        }

        $sourceValue = trim((string) $sourceValue);
        if ($sourceValue === '') {
            return '';
        }

        return $sourceValue . '=' . $sourceValue . '{*}';
    }

    private function extractSelectedIndexes(mixed $sourceValue): array {
        if (is_string($sourceValue) && (str_contains($sourceValue, '{|}') || str_contains($sourceValue, '='))) {
            $selected = [];
            foreach (explode('{|}', html_entity_decode($sourceValue)) as $index => $option) {
                if ($option !== '' && str_contains($option, '{*}')) {
                    $selected[(string) $index] = (string) $index;
                }
            }
            return $selected;
        }

        if (is_array($sourceValue)) {
            $selected = [];
            foreach ($sourceValue as $item) {
                $item = trim((string) $item);
                if ($item !== '') {
                    $selected[$item] = $item;
                }
            }
            return $selected;
        }

        $sourceValue = trim((string) $sourceValue);
        if ($sourceValue === '') {
            return [];
        }

        if (str_contains($sourceValue, ',')) {
            $selected = [];
            foreach (explode(',', $sourceValue) as $item) {
                $item = trim((string) $item);
                if ($item !== '') {
                    $selected[$item] = $item;
                }
            }
            return $selected;
        }

        return ['0' => '0'];
    }

    private function normalizeFileValue(mixed $sourceValue): string {
        if (is_array($sourceValue)) {
            $sourceValue = implode(',', array_filter(array_map(static function ($item): string {
                return trim((string) $item);
            }, $sourceValue), static fn(string $item): bool => $item !== ''));
        }

        return trim((string) $sourceValue);
    }

    private function normalizeScalarValue(mixed $sourceValue, int $multiple): mixed {
        if ($multiple) {
            if (!is_array($sourceValue)) {
                $sourceValue = $sourceValue === '' ? [] : [$sourceValue];
            }
            return array_values(array_map(static function ($item): string {
                return (string) $item;
            }, $sourceValue));
        }

        if (is_array($sourceValue)) {
            $sourceValue = reset($sourceValue);
        }

        return is_scalar($sourceValue) ? (string) $sourceValue : '';
    }

}
