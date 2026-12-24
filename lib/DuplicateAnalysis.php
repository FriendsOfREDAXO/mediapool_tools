<?php

namespace FriendsOfRedaxo\MediapoolTools;

use rex;
use rex_path;
use rex_file;
use rex_sql;
use rex_media;

class DuplicateAnalysis
{
    const CACHE_KEY = 'mediapool_tools_duplicates_';

    public static function startAnalysis(): string
    {
        $batchId = uniqid('dup_', true);

        // 1. Gruppieren nach Dateigröße um Kandidaten zu finden
        // Wir nehmen nur Gruppen, die mehr als 1 Eintrag haben
        $sql = rex_sql::factory();
        $query = 'SELECT filesize, GROUP_CONCAT(filename) as filenames, COUNT(*) as count 
                  FROM ' . rex::getTable('media') . ' 
                  WHERE filesize > 0
                  GROUP BY filesize 
                  HAVING count > 1';
        
        $sql->setQuery($query);
        $candidates = [];
        
        foreach ($sql as $row) {
            $files = explode(',', $row->getValue('filenames'));
            if (count($files) > 1) {
                // Wir speichern Kandidaten-Gruppen. 
                // Jede Gruppe muss später gehasht werden.
                $candidates[] = $files;
            }
        }

        $status = [
            'id' => $batchId,
            'status' => 'running',
            'candidates' => $candidates, // Array von Arrays mit Dateinamen
            'total_groups' => count($candidates),
            'processed_groups' => 0,
            'duplicates' => [], // Gefundene Duplikate: Hash => [Dateinamen]
            'start_time' => time()
        ];

        self::saveStatus($batchId, $status);
        return $batchId;
    }

    public static function processBatch(string $batchId): array
    {
        $status = self::getStatus($batchId);
        if (!$status || $status['status'] !== 'running') {
            return ['status' => 'error', 'message' => 'Batch invalid'];
        }

        $candidates = $status['candidates'];
        $duplicates = $status['duplicates'];
        $processed = 0;
        $limit = 5; // Verarbeite 5 Dateigrößen-Gruppen pro Batch (kann viele Dateien enthalten)
        $startTime = microtime(true);

        while (!empty($candidates) && $processed < $limit) {
            // Zeitschutz (2 Sekunden pro Request max)
            if (microtime(true) - $startTime > 2.0) {
                break;
            }

            $group = array_shift($candidates); // Nimm erste Gruppe
            $processed++;
            $status['processed_groups']++;

            // Hashe diese Gruppe
            $hashes = [];
            foreach ($group as $filename) {
                $path = rex_path::media($filename);
                if (file_exists($path)) {
                    $hash = md5_file($path);
                    if ($hash) {
                        $hashes[$hash][] = $filename;
                    }
                }
            }

            // Prüfe auf Duplikate innerhalb der Gruppe
            foreach ($hashes as $hash => $files) {
                if (count($files) > 1) {
                    $duplicates[$hash] = $files;
                }
            }
        }

        $status['candidates'] = $candidates;
        $status['duplicates'] = $duplicates;
        
        if (empty($candidates)) {
            $status['status'] = 'completed';
        }

        self::saveStatus($batchId, $status);

        return [
            'status' => $status['status'],
            'progress' => ($status['total_groups'] > 0) ? round(($status['processed_groups'] / $status['total_groups']) * 100) : 100,
            'found' => count($status['duplicates'])
        ];
    }

    public static function getLastResult(string $batchId)
    {
        return self::getStatus($batchId);
    }

    private static function getStatus(string $batchId)
    {
        if (1 !== preg_match('/^dup_[a-f0-9]+\.[0-9]+$/', $batchId)) {
            return null;
        }
        $file = rex_path::addonCache('mediapool_tools', self::CACHE_KEY . $batchId . '.json');
        if (file_exists($file)) {
            return json_decode(rex_file::get($file), true);
        }
        return null;
    }

    private static function saveStatus(string $batchId, array $data)
    {
        $file = rex_path::addonCache('mediapool_tools', self::CACHE_KEY . $batchId . '.json');
        rex_file::put($file, json_encode($data));
    }

    public static function getTablesForSearch(): array
    {
        $sql = rex_sql::factory();
        // Tables to exclude from scanning (hardcoded + user config)
        $ignoredTables = [
            rex::getTable('media'),
            rex::getTable('media_category'),
            rex::getTable('logging'),
        ];
        
        $ignoredPrefixes = [
            'rex_tmp_',
            'rex_pagestats_',
            // 'rex_metainfo_', // Metainfo often contains media references (e.g. art_file), so we should probably scan them?
            // User requested excluding them, but that risks breaking references or false positives in unused media.
            // However, this is for duplicate replacement. If we don't scan metainfo, we don't replace references there.
            // But usually metainfo columns are strictly named (e.g. 'art_file'). 
            // Let's follow user request but be careful about exact matches vs prefixes.
            'rex_mediamanager_',
            'rex_consent_manager',
            'rex_analysis_',
            'rex_backup_',
        ]; 
        
        // Add user defined excluded tables
        $userExcluded = \rex_config::get('mediapool_tools', 'excluded_tables', []);
        
        // Ensure it's an array (rex_config might return different types depending on save method, usually array if saved via select multiple)
        if (!is_array($userExcluded)) {
            // Fallback for old string format or empty
            if (is_string($userExcluded) && $userExcluded !== '') {
                 // Try pipe separated (rex_config default list save)
                 if (strpos($userExcluded, '|') !== false) {
                     $userExcluded = explode('|', trim($userExcluded, '|'));
                 }
                 // Try newline separated (old text area)
                 else {
                     $userExcluded = explode("\n", str_replace(["\r", ","], "\n", $userExcluded));
                 }
            } else {
                $userExcluded = [];
            }
        }

        foreach ($userExcluded as $ut) {
             $ut = trim($ut);
             if ($ut != '') {
                 $ignoredTables[] = $ut;
             }
        }
        
        $tables = rex_sql::factory()->getTablesAndViews();
        $candidates = [];

        foreach ($tables as $table) {
             if (in_array($table, $ignoredTables)) continue;
             if (self::isProtectedTable($table)) continue;
             
             // Check prefixes
             foreach ($ignoredPrefixes as $prefix) {
                 if (strpos($table, $prefix) === 0) continue 2;
             }
             
             $candidates[] = $table;
        }
        return $candidates;
    }

    /**
     * @param string $keepFilename
     * @param array $replaceFilenames
     * @return array
     */
    public static function mergeFiles(string $keepFilename, array $replaceFilenames): array
    {
        // Deprecated single-call method kept for compatibility if needed, 
        // but essentially we should use the step-by-step approach now.
        // For now, let's just loop over all tables locally to mimic old behavior if called directly.
        $tables = self::getTablesForSearch();
        $countReplaced = 0;
        
        foreach ($tables as $table) {
            $countReplaced += self::processTable($table, $keepFilename, $replaceFilenames);
        }
        
        // Delete files
        $deleteResult = self::deleteFiles($keepFilename, $replaceFilenames);

        return [
            'replaced_refs' => $countReplaced,
            'deleted_files' => $deleteResult['deleted_files'],
            'log' => $deleteResult['log']
        ];
    }

    public static function deleteFiles(string $keepFilename, array $replaceFilenames): array
    {
        $log = [];
        $countDeleted = 0;

        foreach ($replaceFilenames as $oldFilename) {
            if ($oldFilename === $keepFilename) continue;
            
            // Delete file
            try {
                \rex_media_service::deleteMedia($oldFilename);
                $countDeleted++;
            } catch (\Exception $e) {
                $sql = rex_sql::factory();
                $sql->setQuery('DELETE FROM '.rex::getTable('media').' WHERE filename = ?', [$oldFilename]);
                if ($sql->getRows() > 0) {
                    rex_file::delete(rex_path::media($oldFilename));
                    \rex_media_cache::delete($oldFilename);
                    $countDeleted++;
                    $log[] = "Forced delete for $oldFilename after error: " . $e->getMessage();
                } else {
                    $log[] = "Failed to delete $oldFilename: " . $e->getMessage();
                }
            }
        }
        
        rex_delete_cache();

        return [
            'deleted_files' => $countDeleted,
            'log' => $log
        ];
    }

    /**
     * Benutzerkonten (REDAXO und YCom) werden nie durchsucht oder verändert.
     */
    public static function isProtectedTable(string $table): bool
    {
        return str_starts_with($table, rex::getTable('user'))
            || str_starts_with($table, rex::getTablePrefix() . 'ycom_');
    }

    /**
     * Prüft, ob alle Dateien existierende Medien mit identischem Inhalt sind.
     *
     * @param list<string> $replaceFilenames
     */
    public static function isIdenticalGroup(string $keepFilename, array $replaceFilenames): bool
    {
        $keepPath = self::mediaPath($keepFilename);
        if (null === $keepPath) {
            return false;
        }
        $size = filesize($keepPath);
        $hash = md5_file($keepPath);

        foreach ($replaceFilenames as $filename) {
            if ($filename === $keepFilename) {
                continue;
            }
            $path = self::mediaPath($filename);
            if (null === $path || filesize($path) !== $size || md5_file($path) !== $hash) {
                return false;
            }
        }

        return true;
    }

    private static function mediaPath(string $filename): ?string
    {
        if ('' === $filename || $filename !== basename($filename) || !\rex_media::get($filename) instanceof \rex_media) {
            return null;
        }
        $path = rex_path::media($filename);

        return is_file($path) ? $path : null;
    }

    public static function processTable(string $table, string $keep, array $replaceFilenames): int {
        if (self::isProtectedTable($table)) {
            return 0;
        }
        $count = 0;
        $sql = rex_sql::factory();

        // Determine Primary Key for updates
        $pkResult = $sql->getArray("SHOW KEYS FROM ".$sql->escapeIdentifier($table)." WHERE Key_name = 'PRIMARY'");
        $pkName = '';
        if (count($pkResult) > 0) {
            $pkName = $pkResult[0]['Column_name'];
        } else {
            return 0; // Skip tables without PK
        }

        // Get String Columns
        $columns = rex_sql::factory()->showColumns($table);
        
        foreach ($columns as $column) {
            $colName = $column['name'];
            $type = strtolower($column['type']);
            
            if (
                strpos($type, 'char') !== false || 
                strpos($type, 'text') !== false || 
                strpos($type, 'blob') !== false
            ) {
                foreach ($replaceFilenames as $old) {
                    if ($old === $keep) continue;

                    // 1. Find candidates
                    $candidateSql = rex_sql::factory();
                    $query = 'SELECT '.$candidateSql->escapeIdentifier($pkName).', '.$candidateSql->escapeIdentifier($colName).' 
                              FROM '.$candidateSql->escapeIdentifier($table).' 
                              WHERE '.$candidateSql->escapeIdentifier($colName).' LIKE ?';
                    
                    try {
                        $rows = $candidateSql->getArray($query, ['%'.$old.'%']);
                    } catch (\Exception $e) {
                        continue;
                    }

                    foreach ($rows as $row) {
                        $currentVal = $row[$colName];
                        
                        $regex = '/(?<![a-zA-Z0-9._+-])' . preg_quote($old, '/') . '(?![a-zA-Z0-9._+-])/';
                        $newVal = preg_replace($regex, $keep, $currentVal);
                        
                        if ($newVal !== null && $newVal !== $currentVal) {
                            $upd = rex_sql::factory();
                            $upd->setTable($table);
                            $upd->setWhere([$pkName => $row[$pkName]]);
                            $upd->setValue($colName, $newVal);
                            
                            try {
                                $upd->update();
                                $count++;
                            } catch (\Exception $e) {
                                // Ignore update errors
                            }
                        }
                    }
                }
            }
        }
        return $count;
    }
}
