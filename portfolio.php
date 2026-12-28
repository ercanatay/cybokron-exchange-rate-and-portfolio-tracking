<?php
/**
 * portfolio.php — Portfolio Management Page
 * Cybokron Exchange Rate & Portfolio Tracking
 */

require_once __DIR__ . '/includes/helpers.php';
require_once __DIR__ . '/includes/PortfolioAnalytics.php';
require_once __DIR__ . '/includes/ui.php';
cybokron_init();
applySecurityHeaders();
ensureWebSessionStarted();
Auth::init();
requirePortfolioAccessForWeb();

// Handle form submissions
$message = '';
$messageType = '';
$fieldErrors = [];
$defaultBuyDate = date('Y-m-d');
$formValues = [
    'currency_code' => '',
    'bank_slug' => '',
    'amount' => '',
    'buy_rate' => '',
    'buy_date' => $defaultBuyDate,
    'notes' => '',
    'group_id' => '',
    'installment_count' => '',
    'installment_card' => Portfolio::INSTALLMENT_DEFAULT_CARD,
    'installment_statement_day' => (string) Portfolio::INSTALLMENT_DEFAULT_STATEMENT_DAY,
    'installment_due_days' => (string) Portfolio::INSTALLMENT_DEFAULT_DUE_DAYS,
];
$editId = null;
$editItem = null;

if (isset($_GET['edit']) && is_numeric($_GET['edit'])) {
    $editId = (int) $_GET['edit'];
    $summary = Portfolio::getSummary();
    foreach ($summary['items'] as $item) {
        if ((int) $item['id'] === $editId) {
            $editItem = $item;
            $formValues = [
                'currency_code' => (string) $item['currency_code'],
                'bank_slug' => (string) ($item['bank_slug'] ?? ''),
                'amount' => (string) $item['amount'],
                'buy_rate' => (string) $item['buy_rate'],
                'buy_date' => (string) $item['buy_date'],
                'notes' => (string) ($item['notes'] ?? ''),
                'group_id' => (string) ($item['group_id'] ?? ''),
                'installment_count' => (string) ($item['installment_count'] ?? ''),
                'installment_card' => (string) ($item['installment_card'] ?? Portfolio::INSTALLMENT_DEFAULT_CARD),
                'installment_statement_day' => (string) ($item['installment_statement_day'] ?? Portfolio::INSTALLMENT_DEFAULT_STATEMENT_DAY),
                'installment_due_days' => (string) ($item['installment_due_days'] ?? Portfolio::INSTALLMENT_DEFAULT_DUE_DAYS),
            ];
            break;
        }
    }
    if (!$editItem) {
        $editId = null;
    }
}

/**
 * Map portfolio validation exception to a specific form field.
 */
function portfolioFieldFromExceptionMessage(string $message): ?string
{
    $text = strtolower($message);

    if (preg_match('/installment_(?:count|card|statement_day|due_days)/', $text, $match)) {
        return $match[0];
    }
    // Checked first: this message also mentions "currency" but belongs to the bank field.
    if (str_contains($text, 'bank_currency_mismatch')) {
        return 'bank_slug';
    }
    if (str_contains($text, 'currency_code') || str_contains($text, 'currency')) {
        return 'currency_code';
    }
    if (str_contains($text, 'bank_slug') || str_contains($text, 'bank')) {
        return 'bank_slug';
    }
    if (str_contains($text, 'amount')) {
        return 'amount';
    }
    if (str_contains($text, 'buy_rate')) {
        return 'buy_rate';
    }
    if (str_contains($text, 'buy_date')) {
        return 'buy_date';
    }
    if (str_contains($text, 'notes')) {
        return 'notes';
    }

    return null;
}

function portfolioFieldErrorText(string $field, string $message): string
{
    if (str_contains(strtolower($message), 'bank_currency_mismatch')) {
        return t('portfolio.form.error.bank_currency_mismatch');
    }

    return t('portfolio.form.error.' . $field);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'add') {
        $rawBuyDate = trim((string) ($_POST['buy_date'] ?? $defaultBuyDate));

        // Convert DD.MM.YYYY or DD/MM/YYYY to YYYY-MM-DD
        if (preg_match('/^(\d{2})[\.\/](\d{2})[\.\/](\d{4})$/', $rawBuyDate, $matches)) {
            $rawBuyDate = $matches[3] . '-' . $matches[2] . '-' . $matches[1];
        }

        $formValues = [
            'currency_code' => trim((string) ($_POST['currency_code'] ?? '')),
            'bank_slug' => trim((string) ($_POST['bank_slug'] ?? '')),
            'amount' => trim((string) ($_POST['amount'] ?? '')),
            'buy_rate' => trim((string) ($_POST['buy_rate'] ?? '')),
            'buy_date' => $rawBuyDate,
            'notes' => trim((string) ($_POST['notes'] ?? '')),
            'group_id' => trim((string) ($_POST['group_id'] ?? '')),
            'installment_count' => trim((string) ($_POST['installment_count'] ?? '')),
            'installment_card' => trim((string) ($_POST['installment_card'] ?? '')),
            'installment_statement_day' => trim((string) ($_POST['installment_statement_day'] ?? '')),
            'installment_due_days' => trim((string) ($_POST['installment_due_days'] ?? '')),
        ];

        if ($formValues['buy_date'] === '') {
            $formValues['buy_date'] = $defaultBuyDate;
        }
    }

    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $message = t('common.invalid_request');
        $messageType = 'error';
    }

    if ($messageType === '' && $action === 'update_rates') {
        if (Auth::check() && Auth::isAdmin()) {
            $result = executeRateUpdate();
            $message = $result['success'] ? t('admin.rates_updated_success') : (t('admin.rates_updated_error') . ': ' . $result['message']);
            $messageType = $result['success'] ? 'success' : 'error';
        }
    }

    if ($messageType === '' && $action === 'add') {
        try {
            $lastInsertedId = Portfolio::add([
                'currency_code' => $formValues['currency_code'],
                'bank_slug' => $formValues['bank_slug'],
                'amount' => $formValues['amount'],
                'buy_rate' => $formValues['buy_rate'],
                'buy_date' => $formValues['buy_date'],
                'notes' => $formValues['notes'],
                'group_id' => $formValues['group_id'],
                'installment_count' => $formValues['installment_count'],
                'installment_card' => $formValues['installment_card'],
                'installment_statement_day' => $formValues['installment_statement_day'],
                'installment_due_days' => $formValues['installment_due_days'],
            ]);
            $message = t('portfolio.message.added');
            $messageType = 'success';
            $formValues = [
                'currency_code' => '',
                'bank_slug' => '',
                'amount' => '',
                'buy_rate' => '',
                'buy_date' => $defaultBuyDate,
                'notes' => '',
                'group_id' => '',
                'installment_count' => '',
                'installment_card' => Portfolio::INSTALLMENT_DEFAULT_CARD,
                'installment_statement_day' => (string) Portfolio::INSTALLMENT_DEFAULT_STATEMENT_DAY,
                'installment_due_days' => (string) Portfolio::INSTALLMENT_DEFAULT_DUE_DAYS,
            ];
        } catch (Throwable $e) {
            $isClientError = $e instanceof InvalidArgumentException;

            // Security: avoid leaking exception details into user-visible responses.
            cybokron_log(
                sprintf(
                    'Portfolio action failed action=%s code=%d detail=%s',
                    $action,
                    $isClientError ? 400 : 500,
                    $e->getMessage()
                ),
                'ERROR'
            );

            if ($isClientError) {
                $field = portfolioFieldFromExceptionMessage($e->getMessage());
                if ($field !== null) {
                    $fieldErrors[$field] = portfolioFieldErrorText($field, $e->getMessage());
                    $message = $fieldErrors[$field];
                } else {
                    $message = t('common.invalid_request');
                }
            } else {
                $message = t('portfolio.message.error_generic');
            }
            $messageType = 'error';
        }
    }

    if ($messageType === '' && $action === 'edit' && !empty($_POST['id'])) {
        try {
            $id = (int) $_POST['id'];
            $rawBuyDate = trim((string) ($_POST['buy_date'] ?? ''));

            // Convert DD.MM.YYYY or DD/MM/YYYY to YYYY-MM-DD
            if (preg_match('/^(\d{2})[\.\/](\d{2})[\.\/](\d{4})$/', $rawBuyDate, $matches)) {
                $rawBuyDate = $matches[3] . '-' . $matches[2] . '-' . $matches[1];
            }

            $updateData = [
                'amount' => trim((string) ($_POST['amount'] ?? '')),
                'buy_rate' => trim((string) ($_POST['buy_rate'] ?? '')),
                'buy_date' => $rawBuyDate,
                'notes' => trim((string) ($_POST['notes'] ?? '')),
                'bank_slug' => trim((string) ($_POST['bank_slug'] ?? '')),
                'group_id' => trim((string) ($_POST['group_id'] ?? '')),
                'installment_count' => trim((string) ($_POST['installment_count'] ?? '')),
                'installment_card' => trim((string) ($_POST['installment_card'] ?? '')),
                'installment_statement_day' => trim((string) ($_POST['installment_statement_day'] ?? '')),
                'installment_due_days' => trim((string) ($_POST['installment_due_days'] ?? '')),
            ];
            if ($updateData['buy_date'] === '') {
                $updateData['buy_date'] = $defaultBuyDate;
            }
            if (Portfolio::update($id, $updateData)) {
                $message = t('portfolio.message.updated');
                $messageType = 'success';
                $editId = null;
                $editItem = null;
            } else {
                $message = t('portfolio.message.purchase_missing');
                $messageType = 'error';
            }
        } catch (Throwable $e) {
            $formValues = array_merge($formValues, $updateData ?? []);
            $isClientError = $e instanceof InvalidArgumentException;
            cybokron_log(sprintf('Portfolio edit failed id=%d detail=%s', (int) $_POST['id'], $e->getMessage()), 'ERROR');
            $message = $isClientError ? t('common.invalid_request') : t('portfolio.message.error_generic');
            $messageType = 'error';
            if ($e instanceof InvalidArgumentException) {
                $field = portfolioFieldFromExceptionMessage($e->getMessage());
                if ($field !== null) {
                    $fieldErrors[$field] = portfolioFieldErrorText($field, $e->getMessage());
                    $message = $fieldErrors[$field];
                }
            }
        }
    }

    if ($messageType === '' && $action === 'delete' && !empty($_POST['id'])) {
        if (Portfolio::delete((int) $_POST['id'])) {
            $message = t('portfolio.message.deleted');
            $messageType = 'success';
        } else {
            $message = t('portfolio.message.purchase_missing');
            $messageType = 'error';
        }
    }

    // Group actions
    if ($messageType === '' && $action === 'add_group') {
        try {
            Portfolio::addGroup([
                'name' => trim((string) ($_POST['group_name'] ?? '')),
                'color' => trim((string) ($_POST['group_color'] ?? '#3b82f6')),
                'icon' => trim((string) ($_POST['group_icon'] ?? '')),
            ]);
            $message = t('portfolio.groups.added');
            $messageType = 'success';
        } catch (Throwable $e) {
            cybokron_log('Group add failed: ' . $e->getMessage(), 'ERROR');
            $message = t('portfolio.groups.error');
            $messageType = 'error';
        }
    }

    if ($messageType === '' && $action === 'edit_group' && !empty($_POST['group_id'])) {
        try {
            $groupSaved = Portfolio::updateGroup((int) $_POST['group_id'], [
                'name' => trim((string) ($_POST['group_name'] ?? '')),
                'color' => trim((string) ($_POST['group_color'] ?? '')),
                'icon' => trim((string) ($_POST['group_icon'] ?? '')),
            ]);
            $message = t($groupSaved ? 'portfolio.groups.updated' : 'portfolio.grp.group.missing');
            $messageType = $groupSaved ? 'success' : 'error';
        } catch (Throwable $e) {
            cybokron_log('Group edit failed: ' . $e->getMessage(), 'ERROR');
            $message = t('portfolio.groups.error');
            $messageType = 'error';
        }
    }

    if ($messageType === '' && $action === 'delete_group' && !empty($_POST['group_id'])) {
        if (Portfolio::deleteGroup((int) $_POST['group_id'])) {
            $message = t('portfolio.groups.deleted');
            $messageType = 'success';
        } else {
            $message = t('portfolio.groups.error');
            $messageType = 'error';
        }
    }

    // Bulk group assign
    if ($messageType === '' && $action === 'bulk_assign_group') {
        $selectedIds = $_POST['selected_ids'] ?? [];
        $bulkGroupId = $_POST['bulk_group_id'] ?? '';
        if (!empty($selectedIds) && is_array($selectedIds)) {
            $gid = $bulkGroupId !== '' ? (int) $bulkGroupId : null;
            $count = Portfolio::bulkAssignGroup($selectedIds, $gid);
            $message = t('portfolio.bulk.success', ['count' => $count]);
            $messageType = 'success';
        } else {
            $message = t('portfolio.bulk.no_selection');
            $messageType = 'error';
        }
    }

    // Bulk group remove
    if ($messageType === '' && $action === 'bulk_remove_group') {
        $selectedIds = $_POST['selected_ids'] ?? [];
        if (!empty($selectedIds) && is_array($selectedIds)) {
            $count = Portfolio::bulkAssignGroup($selectedIds, null);
            $message = t('portfolio.bulk.success', ['count' => $count]);
            $messageType = 'success';
        } else {
            $message = t('portfolio.bulk.no_selection');
            $messageType = 'error';
        }
    }

    // Tag actions
    if ($messageType === '' && $action === 'add_tag') {
        try {
            Portfolio::addTag([
                'name' => trim((string) ($_POST['tag_name'] ?? '')),
                'color' => trim((string) ($_POST['tag_color'] ?? '#8b5cf6')),
            ]);
            $message = t('portfolio.tags.added');
            $messageType = 'success';
        } catch (Throwable $e) {
            cybokron_log('Tag add failed: ' . $e->getMessage(), 'ERROR');
            $message = t('portfolio.tags.error');
            $messageType = 'error';
        }
    }

    if ($messageType === '' && $action === 'edit_tag' && !empty($_POST['tag_id'])) {
        try {
            $tagSaved = Portfolio::updateTag((int) $_POST['tag_id'], [
                'name' => trim((string) ($_POST['tag_name'] ?? '')),
                'color' => trim((string) ($_POST['tag_color'] ?? '')),
            ]);
            $message = t($tagSaved ? 'portfolio.tags.updated' : 'portfolio.grp.tag.missing');
            $messageType = $tagSaved ? 'success' : 'error';
        } catch (Throwable $e) {
            cybokron_log('Tag edit failed: ' . $e->getMessage(), 'ERROR');
            $message = t('portfolio.tags.error');
            $messageType = 'error';
        }
    }

    if ($messageType === '' && $action === 'delete_tag' && !empty($_POST['tag_id'])) {
        if (Portfolio::deleteTag((int) $_POST['tag_id'])) {
            $message = t('portfolio.tags.deleted');
            $messageType = 'success';
        } else {
            $message = t('portfolio.tags.error');
            $messageType = 'error';
        }
    }

    // Inline tag assign (from table row)
    if ($messageType === '' && $action === 'inline_assign_tag') {
        $portfolioId = (int) ($_POST['portfolio_id'] ?? 0);
        $tagId = (int) ($_POST['tag_id'] ?? 0);
        if ($portfolioId > 0 && $tagId > 0 && Portfolio::assignTag($portfolioId, $tagId)) {
            $message = t('portfolio.tags.assigned');
            $messageType = 'success';
        } else {
            $message = t('portfolio.tags.error');
            $messageType = 'error';
        }
    }

    // Inline tag remove (from table row)
    if ($messageType === '' && $action === 'inline_remove_tag') {
        $portfolioId = (int) ($_POST['portfolio_id'] ?? 0);
        $tagId = (int) ($_POST['tag_id'] ?? 0);
        if ($portfolioId > 0 && $tagId > 0 && Portfolio::removeTag($portfolioId, $tagId)) {
            $message = t('portfolio.tags.removed');
            $messageType = 'success';
        } else {
            $message = t('portfolio.tags.error');
            $messageType = 'error';
        }
    }

    // Bulk tag assign
    if ($messageType === '' && $action === 'bulk_assign_tag') {
        $selectedIds = $_POST['selected_ids'] ?? [];
        $bulkTagId = (int) ($_POST['bulk_tag_id'] ?? 0);
        if (!empty($selectedIds) && is_array($selectedIds) && $bulkTagId > 0) {
            $count = Portfolio::bulkAssignTag($selectedIds, $bulkTagId);
            $message = t('portfolio.bulk.success', ['count' => $count]);
            $messageType = 'success';
        } else {
            $message = t('portfolio.bulk.no_selection');
            $messageType = 'error';
        }
    }

    // Bulk tag remove
    if ($messageType === '' && $action === 'bulk_remove_tag') {
        $selectedIds = $_POST['selected_ids'] ?? [];
        $bulkTagId = (int) ($_POST['bulk_tag_id'] ?? 0);
        if (!empty($selectedIds) && is_array($selectedIds) && $bulkTagId > 0) {
            $count = Portfolio::bulkRemoveTag($selectedIds, $bulkTagId);
            $message = t('portfolio.bulk.success', ['count' => $count]);
            $messageType = 'success';
        } else {
            $message = t('portfolio.bulk.no_selection');
            $messageType = 'error';
        }
    }

    // The edit form sends tags_shown=1, so a tag missing from tag_ids was unticked
    if ($messageType === 'success' && $action === 'edit' && isset($_POST['tags_shown'])) {
        $keep = array_map('intval', (array) ($_POST['tag_ids'] ?? []));
        foreach (Portfolio::getAllItemTags()[(int) $_POST['id']] ?? [] as $tag) {
            if (!in_array((int) $tag['id'], $keep, true)) {
                Portfolio::removeTag((int) $_POST['id'], (int) $tag['id']);
            }
        }
    }

    // Assign tags during add/edit
    if ($messageType === 'success' && ($action === 'add' || $action === 'edit')) {
        $tagIds = $_POST['tag_ids'] ?? [];
        if (!empty($tagIds) && is_array($tagIds)) {
            // Get the item id (for add, use the returned ID; for edit, from POST)
            $itemId = $action === 'add'
                ? (int) ($lastInsertedId ?? 0)
                : (int) $_POST['id'];
            if ($itemId > 0) {
                foreach ($tagIds as $tid) {
                    Portfolio::assignTag($itemId, (int) $tid);
                }
            }
        }
    }

    // ── Goal Actions (all require valid CSRF) ──
    if ($messageType === '' && $action === 'add_goal') {
        try {
            $goalId = Portfolio::addGoal([
                'name' => $_POST['goal_name'] ?? '',
                'target_value' => $_POST['goal_target_value'] ?? 0,
                'target_type' => $_POST['goal_target_type'] ?? 'value',
                'target_currency' => $_POST['goal_target_currency'] ?? '',
                'bank_slug' => $_POST['goal_bank_slug'] ?? '',
                'percent_date_mode' => $_POST['goal_percent_date_mode'] ?? 'all',
                'percent_date_start' => $_POST['goal_percent_date_start'] ?? '',
                'percent_date_end' => $_POST['goal_percent_date_end'] ?? '',
                'percent_period_months' => $_POST['goal_percent_period_months'] ?? 12,
                'goal_deadline' => $_POST['goal_deadline'] ?? '',
                'deposit_rate' => $_POST['goal_deposit_rate'] ?? '',
            ]);
            // Add sources if provided
            $srcTypes = $_POST['goal_source_type'] ?? [];
            $srcIds = $_POST['goal_source_id'] ?? [];
            if (is_array($srcTypes) && is_array($srcIds)) {
                foreach ($srcTypes as $i => $st) {
                    if (isset($srcIds[$i]) && (int) $srcIds[$i] > 0) {
                        Portfolio::addGoalSource($goalId, $st, (int) $srcIds[$i]);
                    }
                }
            }
            $message = t('portfolio.goals.added');
            $messageType = 'success';
        } catch (Exception $e) {
            cybokron_log('Goal save failed: ' . $e->getMessage(), 'ERROR');
            $message = $e instanceof InvalidArgumentException ? match (true) {
                str_contains($e->getMessage(), 'name') => t('portfolio.goal.error_name'),
                str_contains($e->getMessage(), 'Currency') => t('portfolio.goal.error_currency'),
                default => t('portfolio.goal.error_target'),
            } : t('portfolio.goals.error');
            $messageType = 'error';
        }
    }

    if ($messageType === '' && $action === 'edit_goal') {
        try {
            $goalId = (int) ($_POST['goal_id'] ?? 0);
            $updated = Portfolio::updateGoal($goalId, [
                'name' => $_POST['goal_name'] ?? '',
                'target_value' => $_POST['goal_target_value'] ?? 0,
                'target_type' => $_POST['goal_target_type'] ?? 'value',
                'target_currency' => $_POST['goal_target_currency'] ?? '',
                'bank_slug' => $_POST['goal_bank_slug'] ?? '',
                'percent_date_mode' => $_POST['goal_percent_date_mode'] ?? 'all',
                'percent_date_start' => $_POST['goal_percent_date_start'] ?? '',
                'percent_date_end' => $_POST['goal_percent_date_end'] ?? '',
                'percent_period_months' => $_POST['goal_percent_period_months'] ?? 12,
                'goal_deadline' => $_POST['goal_deadline'] ?? '',
                'deposit_rate' => $_POST['goal_deposit_rate'] ?? '',
            ]);
            if (!$updated) {
                throw new Exception(t('portfolio.goals.update_failed'));
            }
            // Re-sync sources: remove all then add
            $existingSources = Portfolio::getGoalSources($goalId);
            foreach ($existingSources as $es) {
                Portfolio::removeGoalSource($goalId, $es['source_type'], (int) $es['source_id']);
            }
            $srcTypes = $_POST['goal_source_type'] ?? [];
            $srcIds = $_POST['goal_source_id'] ?? [];
            if (is_array($srcTypes) && is_array($srcIds)) {
                foreach ($srcTypes as $i => $st) {
                    if (isset($srcIds[$i]) && (int) $srcIds[$i] > 0) {
                        Portfolio::addGoalSource($goalId, $st, (int) $srcIds[$i]);
                    }
                }
            }
            $message = t('portfolio.goals.updated');
            $messageType = 'success';
        } catch (Exception $e) {
            cybokron_log('Goal save failed: ' . $e->getMessage(), 'ERROR');
            $message = $e instanceof InvalidArgumentException ? match (true) {
                str_contains($e->getMessage(), 'name') => t('portfolio.goal.error_name'),
                str_contains($e->getMessage(), 'Currency') => t('portfolio.goal.error_currency'),
                default => t('portfolio.goal.error_target'),
            } : t('portfolio.goals.error');
            $messageType = 'error';
        }
    }

    if ($messageType === '' && $action === 'delete_goal') {
        $goalId = (int) ($_POST['goal_id'] ?? 0);
        if ($goalId > 0 && Portfolio::deleteGoal($goalId)) {
            $message = t('portfolio.goals.deleted');
            $messageType = 'success';
        } else {
            $message = t('portfolio.goals.error');
            $messageType = 'error';
        }
    }

    if ($messageType === '' && $action === 'toggle_goal_favorite') {
        $goalId = (int) ($_POST['goal_id'] ?? 0);
        if ($goalId > 0 && Portfolio::toggleGoalFavorite($goalId)) {
            $message = t('portfolio.goals.favorite_toggled');
            $messageType = 'success';
        } else {
            $message = t('portfolio.goals.error');
            $messageType = 'error';
        }
    }

    if ($messageType === '' && $action === 'add_goal_source') {
        $goalId = (int) ($_POST['goal_id'] ?? 0);
        $srcType = $_POST['source_type'] ?? '';
        $srcId = (int) ($_POST['source_id'] ?? 0);
        if ($goalId > 0 && Portfolio::addGoalSource($goalId, $srcType, $srcId)) {
            $message = t('portfolio.goals.source_added');
            $messageType = 'success';
        } else {
            $message = t('portfolio.goals.error');
            $messageType = 'error';
        }
    }

    if ($messageType === '' && $action === 'remove_goal_source') {
        $goalId = (int) ($_POST['goal_id'] ?? 0);
        $srcType = $_POST['source_type'] ?? '';
        $srcId = (int) ($_POST['source_id'] ?? 0);
        if ($goalId > 0 && Portfolio::removeGoalSource($goalId, $srcType, $srcId)) {
            $message = t('portfolio.goals.source_removed');
            $messageType = 'success';
        } else {
            $message = t('portfolio.goals.error');
            $messageType = 'error';
        }
    }
}

$summary = Portfolio::getSummary();
$groups = Portfolio::getGroups();
$tags = Portfolio::getTags();
$itemTags = Portfolio::getAllItemTags();
$goals = Portfolio::getGoals();
$goalSources = Portfolio::getAllGoalSources();
// Build currency sell rates map for currency_value goals (code => sell_rate in TRY)
$currencyRatesMap = [];
$latestRates = getLatestRates(null, null, true);
foreach ($latestRates as $lr) {
    $code = strtoupper($lr['currency_code'] ?? '');
    $sell = (float) ($lr['sell_rate'] ?? 0);
    // Keep highest sell rate per currency (across banks)
    if ($code !== '' && $sell > 0 && (!isset($currencyRatesMap[$code]) || $sell > $currencyRatesMap[$code])) {
        $currencyRatesMap[$code] = $sell;
    }
}
$goalProgress = Portfolio::computeGoalProgress($goals, $summary['items'] ?? [], $itemTags, $goalSources, $currencyRatesMap);
// Read admin default deposit rate for form placeholders
$adminDepositRateRow = Database::queryOne('SELECT value FROM settings WHERE `key` = ?', ['deposit_interest_rate']);
$adminDepositRate = $adminDepositRateRow ? (float) $adminDepositRateRow['value'] : 40.0;
// Check if deposit comparison is enabled
$depositComparisonRow = Database::queryOne('SELECT value FROM settings WHERE `key` = ?', ['deposit_comparison_enabled']);
$isDepositComparisonEnabled = !$depositComparisonRow || ($depositComparisonRow['value'] ?? '1') === '1';
// Distribution & annualized return will be recalculated after filters are applied
$currencies = Database::query('SELECT code, name_tr, name_en FROM currencies WHERE is_active = 1 ORDER BY code');
$banks = Database::query('SELECT slug, name FROM banks WHERE is_active = 1 ORDER BY name');
$version = getAppVersion();
$currentLocale = getAppLocale();
$availableLocales = getAvailableLocales();
$newTabText = t('common.opens_new_tab');
$csrfToken = getCsrfToken();

// Build delete confirm messages with item counts
$groupDeleteConfirms = [];
foreach ($groups as $g) {
    $groupDeleteConfirms[(int) $g['id']] = t('portfolio.groups.delete_confirm_count', ['count' => (int) $g['item_count']]);
}
$tagDeleteConfirms = [];
foreach ($tags as $tag) {
    $tagDeleteConfirms[(int) $tag['id']] = t('portfolio.tags.delete_confirm_count', ['count' => (int) $tag['item_count']]);
}

// Filters
$filterGroup = $_GET['group'] ?? '';
$filterDateFrom = $_GET['date_from'] ?? '';
$filterDateTo = $_GET['date_to'] ?? '';
$filterTag = $_GET['tag'] ?? '';
$filterCurrencyType = $_GET['currency_type'] ?? '';
$hasFilters = ($filterGroup !== '' || $filterDateFrom !== '' || $filterDateTo !== '' || $filterTag !== '' || $filterCurrencyType !== '');

// Apply filters to items
$filteredItems = $summary['items'];
if ($filterGroup !== '') {
    if ($filterGroup === 'none') {
        $filteredItems = array_filter($filteredItems, fn($item) => empty($item['group_id']));
    } else {
        $gid = (int) $filterGroup;
        $filteredItems = array_filter($filteredItems, fn($item) => (int) ($item['group_id'] ?? 0) === $gid);
    }
}
if ($filterDateFrom !== '') {
    $filteredItems = array_filter($filteredItems, fn($item) => $item['buy_date'] >= $filterDateFrom);
}
if ($filterDateTo !== '') {
    $filteredItems = array_filter($filteredItems, fn($item) => $item['buy_date'] <= $filterDateTo);
}
// Currency type filter (precious_metal = gold/silver incl. physical gold, fiat = currencies only)
$metalCurrencyTypes = ['precious_metal', 'physical_gold'];
if ($filterCurrencyType === 'precious_metal') {
    $filteredItems = array_filter($filteredItems, fn($item) => in_array($item['currency_type'] ?? '', $metalCurrencyTypes, true));
} elseif ($filterCurrencyType === 'fiat') {
    $filteredItems = array_filter($filteredItems, fn($item) => ($item['currency_type'] ?? '') === 'fiat');
}

// Tag filter
if ($filterTag !== '') {
    if ($filterTag === 'none') {
        $filteredItems = array_filter($filteredItems, function ($item) use ($itemTags) {
            return empty($itemTags[(int) $item['id']]);
        });
    } else {
        $tagId = (int) $filterTag;
        $filteredItems = array_filter($filteredItems, function ($item) use ($itemTags, $tagId) {
            $tags = $itemTags[(int) $item['id']] ?? [];
            foreach ($tags as $t) {
                if ((int) $t['id'] === $tagId)
                    return true;
            }
            return false;
        });
    }
}
$filteredItems = array_values($filteredItems);

// Compute group analytics when group filter active
$groupAnalytics = null;
if ($filterGroup !== '' && $filterGroup !== 'none') {
    $gCost = 0.0;
    $gValue = 0.0;
    foreach ($filteredItems as $fi) {
        $gCost += (float) $fi['cost_try'];
        $gValue += (float) $fi['value_try'];
    }
    $gPl = $gValue - $gCost;
    $gPlPercent = $gCost > 0 ? ($gPl / $gCost * 100) : 0;
    $gName = '';
    foreach ($groups as $g) {
        if ((int) $g['id'] === (int) $filterGroup) {
            $gName = ($g['icon'] ? $g['icon'] . ' ' : '') . $g['name'];
            break;
        }
    }
    $groupAnalytics = [
        'name' => $gName,
        'cost' => $gCost,
        'value' => $gValue,
        'pl' => $gPl,
        'pl_percent' => $gPlPercent,
    ];
}

// Compute tag analytics when tag filter active
$tagAnalytics = null;
if ($filterTag !== '' && $filterTag !== 'none') {
    $tCost = 0.0;
    $tValue = 0.0;
    foreach ($filteredItems as $fi) {
        $tCost += (float) $fi['cost_try'];
        $tValue += (float) $fi['value_try'];
    }
    $tPl = $tValue - $tCost;
    $tPlPercent = $tCost > 0 ? ($tPl / $tCost * 100) : 0;
    $tName = '';
    foreach ($tags as $tag) {
        if ((int) $tag['id'] === (int) $filterTag) {
            $tName = $tag['name'];
            break;
        }
    }
    $tagAnalytics = [
        'name' => $tName,
        'cost' => $tCost,
        'value' => $tValue,
        'pl' => $tPl,
        'pl_percent' => $tPlPercent,
    ];
}

// Compute filtered totals
$filteredTotalCost = 0.0;
$filteredTotalValue = 0.0;
foreach ($filteredItems as $fi) {
    $filteredTotalCost += (float) $fi['cost_try'];
    $filteredTotalValue += (float) $fi['value_try'];
}
$filteredProfitLoss = $filteredTotalValue - $filteredTotalCost;
$filteredProfitPercent = $filteredTotalCost > 0 ? ($filteredProfitLoss / $filteredTotalCost * 100) : 0;

// Compute currency totals for filtered items (e.g. total XAU, total XAG)
$filteredCurrencyTotals = [];
if ($hasFilters && !empty($filteredItems)) {
    foreach ($filteredItems as $fi) {
        $code = $fi['currency_code'] ?? '';
        if ($code === '') continue;
        if (!isset($filteredCurrencyTotals[$code])) {
            $filteredCurrencyTotals[$code] = [
                'code' => $code,
                'name' => $fi['currency_name_tr'] ?? $fi['currency_name'] ?? $code,
                'symbol' => $fi['currency_symbol'] ?? $code,
                'type' => $fi['currency_type'] ?? 'fiat',
                'total_amount' => 0.0,
            ];
        }
        $filteredCurrencyTotals[$code]['total_amount'] += (float) $fi['amount'];
    }
    // Sort: precious metals (physical gold next to them) first, then by code
    uasort($filteredCurrencyTotals, function ($a, $b) {
        $typeOrder = ['precious_metal' => 0, 'physical_gold' => 0, 'crypto' => 1, 'fiat' => 2];
        $aOrder = $typeOrder[$a['type']] ?? 9;
        $bOrder = $typeOrder[$b['type']] ?? 9;
        if ($aOrder !== $bOrder) return $aOrder - $bOrder;
        return strcmp($a['code'], $b['code']);
    });
}

// Compute distribution & annualized return based on filtered items when filter active
$analyticsItems = $hasFilters ? $filteredItems : ($summary['items'] ?? []);
$distribution = !empty($analyticsItems) ? PortfolioAnalytics::getDistribution($analyticsItems) : [];
$oldestDate = !empty($analyticsItems) ? PortfolioAnalytics::getOldestDate($analyticsItems) : null;
$analyticsCost = $hasFilters ? $filteredTotalCost : (float) $summary['total_cost'];
$analyticsValue = $hasFilters ? $filteredTotalValue : (float) $summary['total_value'];
$annualizedReturn = ($oldestDate && $analyticsCost > 0)
    ? PortfolioAnalytics::annualizedReturn($analyticsCost, $analyticsValue, $oldestDate)
    : null;

// ── View: ?view=… wins; otherwise the action, an edit link or a filter decides ──
$portfolioTabs = [
    'overview' => [t('portfolio.nav.overview'), 'portfolio.php'],
    'purchases' => [t('portfolio.nav.purchases'), 'portfolio.php?view=purchases'],
    'goals' => [t('portfolio.nav.goals'), 'portfolio.php?view=goals'],
    'groups' => [t('portfolio.nav.groups'), 'portfolio.php?view=groups'],
];
// view => tab it belongs to
$portfolioViews = ['overview' => 'overview', 'purchases' => 'purchases', 'purchase_form' => 'purchases', 'goals' => 'goals', 'goal_form' => 'goals', 'groups' => 'groups'];
$view = is_string($_GET['view'] ?? null) ? $_GET['view'] : '';
if (!isset($portfolioViews[$view])) {
    $view = isset($_GET['edit']) ? 'purchase_form' : ($hasFilters ? 'purchases' : 'overview');
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedAction = (string) ($_POST['action'] ?? '');
    $failed = $messageType === 'error';
    $view = match (true) {
        $postedAction === 'add', $postedAction === 'edit' => $failed ? 'purchase_form' : 'purchases',
        $postedAction === 'add_goal', $postedAction === 'edit_goal' => $failed ? 'goal_form' : 'goals',
        default => $view,
    };
}
if ($view === 'purchase_form' && isset($_GET['edit']) && $editId === null) {
    $view = 'purchases';
    if ($messageType === '') {
        $message = t('portfolio.message.purchase_missing');
        $messageType = 'error';
    }
}

define('CYBOKRON_VIEW', $view);
// Each view may set these before its first output is used below
$viewCss = [];
$viewScripts = [];
$viewDialogs = '';
$headActions = null;
ob_start();
require __DIR__ . '/includes/views/portfolio/' . $view . '.php';
$viewHtml = ob_get_clean();

ui_page_start([
    'title' => t('portfolio.page_title'),
    'description' => t('seo.portfolio_description'),
    'page' => 'portfolio.php',
    'active' => 'portfolio',
    'css' => $viewCss,
]);
echo ui_head(t('nav.portfolio'), '', $headActions ?? ui_btn(t('portfolio.nav.new_purchase'), 'pri', 'plus', ['href' => 'portfolio.php?view=purchase_form']));
echo ui_tabs($portfolioTabs, $portfolioViews[$view], t('nav.portfolio'));
echo ui_flash($message, $messageType);
echo $viewHtml;
ui_page_end($viewScripts, $viewDialogs);
