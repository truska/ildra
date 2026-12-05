<?php
declare(strict_types=1);

/** Fixed definitions: request values never become SQL identifiers. */
function contentArchiveTypes(): array
{
    return [
        'news'=>['table'=>'news_articles','flag'=>'is_archived','visible'=>'is_published','name'=>'headline','label'=>'News & Ride Reports'],
        'library'=>['table'=>'asset_library','flag'=>'archived','visible'=>'show_in_selectors','name'=>'name','label'=>'Document & Image Library'],
        'advertising'=>['table'=>'advertising','flag'=>'archived','visible'=>'show_on_web','name'=>'name','label'=>'Advertising'],
        'faqs'=>['table'=>'faqs','flag'=>'is_archived','visible'=>'is_published','name'=>'question','label'=>'FAQs'],
    ];
}

function contentArchiveType(string $type): array
{
    return contentArchiveTypes()[$type] ?? throw new InvalidArgumentException('Invalid content archive type.');
}

/** Call before starting an archive transaction. Existing records remain active. */
function ensureContentArchiveColumn(PDO $pdo, string $type): void
{
    $definition = contentArchiveType($type);
    if (!in_array($type, ['news','faqs'], true)) return;
    $table = $definition['table'];
    if ($type === 'faqs' && !table_column_exists($pdo, $table, 'is_published')) {
        $pdo->exec("ALTER TABLE faqs ADD COLUMN is_published TINYINT(1) NOT NULL DEFAULT 1");
    }
    if (!table_column_exists($pdo, $table, 'is_archived')) {
        $pdo->exec("ALTER TABLE `$table` ADD COLUMN is_archived TINYINT(1) NOT NULL DEFAULT 0");
    }
}

function fetchArchivedContent(PDO $pdo, string $type): array
{
    $d = contentArchiveType($type);
    return $pdo->query("SELECT *, `{$d['name']}` AS archive_name FROM `{$d['table']}` WHERE `{$d['flag']}`=1 ORDER BY updated_at DESC, id DESC")->fetchAll();
}

function archiveContentItem(PDO $pdo, string $type, int $id, string $confirmation, array &$alerts): bool
{
    if ($confirmation !== 'DELETE' || $id <= 0) {
        $alerts[] = ['type'=>'danger','message'=>'Type DELETE in capital letters to confirm archiving. Nothing was archived.'];
        return false;
    }
    return changeContentArchiveState($pdo, $type, $id, true, $alerts);
}

/** Restore remains unpublished/unavailable where the section supports that state. */
function changeContentArchiveState(PDO $pdo, string $type, int $id, bool $archive, array &$alerts): bool
{
    $d = contentArchiveType($type);
    try {
        $visibility = $d['visible'] ? ", `{$d['visible']}`=0" : '';
        $stmt = $pdo->prepare("UPDATE `{$d['table']}` SET `{$d['flag']}`=?$visibility WHERE id=? AND `{$d['flag']}`=?");
        $stmt->execute([$archive ? 1 : 0, $id, $archive ? 0 : 1]);
        if (!$stmt->rowCount()) {
            $alerts[] = ['type'=>'danger','message'=>'The item was not found or its archive status has changed.'];
            return false;
        }
        return true;
    } catch (Throwable $e) {
        $alerts[] = ['type'=>'danger','message'=>'Could not change the content archive status. Please try again.'];
        return false;
    }
}
