<?php
/**
 * 项目模块相关的共用逻辑
 */

if (!function_exists('ensureProjectModulesForDelivery')) {
    /**
     * 把交付记录（deliver_package）里出现、但项目模块表（project_modules）里还没有记录的模块自动补齐。
     *
     * 对齐方式：deliver_package.module_id = project_modules.module_id（同一项目内唯一）。
     * - 只补齐模块库（modules）中真实存在的 module_id，避免产生指向不存在模块的脏记录；
     * - 分支优先取交付包里解析出的 build_branch，没有则退回模块自身的 main_branch；
     * - 同时把版本/提交/构建ID一并写入，状态先置为「未知」，后续同步流程会照常刷新状态。
     *
     * @return array{added:int,names:string[],skipped:int}
     */
    function ensureProjectModulesForDelivery($db, $projectId, $deliveryRecordId)
    {
        $result = ['added' => 0, 'names' => [], 'skipped' => 0];

        if (!$projectId || !$deliveryRecordId) {
            return $result;
        }

        // 交付记录里有、但本项目模块表中还没有对应 module_id 的模块
        $missingModules = $db->fetchAll("
            SELECT dp.module_id, dp.cur_tag, dp.build_commit, dp.build_id, dp.build_branch,
                   m.name AS module_name, m.main_branch
            FROM deliver_package dp
            JOIN modules m ON m.id = dp.module_id
            LEFT JOIN project_modules pm ON pm.module_id = dp.module_id AND pm.project_id = ?
            WHERE dp.delivery_record_id = ?
              AND pm.id IS NULL
              -- 已被 CRP 标记为「已放弃」的模块不再补进项目模块
              AND (dp.build_state IS NULL OR dp.build_state <> '已放弃')
        ", [$projectId, $deliveryRecordId]);

        foreach ($missingModules as $missingModule) {
            $moduleBranch = !empty($missingModule['build_branch'])
                ? $missingModule['build_branch']
                : ($missingModule['main_branch'] ?? null);

            try {
                $db->execute("
                    INSERT IGNORE INTO project_modules
                        (project_id, module_id, module_branch, build_cur_tag, build_commit, build_id, status)
                    VALUES (?, ?, ?, ?, ?, ?, '未知')
                ", [
                    $projectId,
                    $missingModule['module_id'],
                    $moduleBranch,
                    $missingModule['cur_tag'],
                    $missingModule['build_commit'],
                    $missingModule['build_id']
                ]);

                $addedRow = $db->fetch(
                    "SELECT id FROM project_modules WHERE project_id = ? AND module_id = ?",
                    [$projectId, $missingModule['module_id']]
                );

                if ($addedRow) {
                    $result['added']++;
                    $result['names'][] = $missingModule['module_name'] ?: ('模块' . $missingModule['module_id']);
                }
            } catch (Exception $e) {
                error_log("自动添加项目模块失败 module_id={$missingModule['module_id']}: " . $e->getMessage());
                $result['skipped']++;
            }
        }

        // 交付记录里出现、但模块库中根本没有对应模块的，无法按 module_id 补齐
        $unknownModuleCount = $db->fetch("
            SELECT COUNT(DISTINCT dp.module_id) AS cnt
            FROM deliver_package dp
            LEFT JOIN modules m ON m.id = dp.module_id
            WHERE dp.delivery_record_id = ? AND m.id IS NULL
              AND (dp.build_state IS NULL OR dp.build_state <> '已放弃')
        ", [$deliveryRecordId]);

        $result['skipped'] += (int)($unknownModuleCount['cnt'] ?? 0);

        return $result;
    }
}
