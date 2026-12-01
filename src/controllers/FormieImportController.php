<?php

namespace sidecar\craftformieimport\controllers;

use Craft;
use craft\web\Controller;
use craft\web\UploadedFile;
use sidecar\craftformieimport\Plugin;
use verbb\formie\Formie;
use yii\web\Response;

class FormieImportController extends Controller
{
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        $this->requireAdmin();

        return true;
    }

    public function actionIndex(): Response
    {
        $forms = Formie::$plugin->getForms()->getAllForms();

        return $this->renderTemplate('craft-formie-import/formie-import/index', [
            'forms' => $forms,
        ]);
    }

    public function actionMapping(): Response
    {
        $this->requirePostRequest();

        $formHandle = $this->request->getBodyParam('formHandle');
        $isAllForms = ($formHandle === '_all');

        $csvFile = UploadedFile::getInstanceByName('csvFile');
        if (!$csvFile) {
            Craft::$app->getSession()->setError(Craft::t('craft-formie-import', 'Please upload a CSV file.'));
            return $this->redirect('craft-formie-import');
        }

        $allowedExtensions = ['csv', 'txt'];
        if (!in_array(strtolower($csvFile->getExtension()), $allowedExtensions)) {
            Craft::$app->getSession()->setError(Craft::t('craft-formie-import', 'Only CSV files are allowed.'));
            return $this->redirect('craft-formie-import');
        }

        // Clear stale uploads from abandoned flows before writing a new one.
        $this->cleanupStaleTempFiles();

        $tempPath = Craft::$app->getPath()->getTempPath()
            . '/formie-import-' . Craft::$app->getSecurity()->generateRandomString(16) . '.csv';
        $csvFile->saveAs($tempPath);

        $service = Plugin::getInstance()->import;
        $headers = $service->readCsvHeaders($tempPath);
        $formNames = $service->getFormNamesFromCsv($tempPath);

        $fh = fopen($tempPath, 'r');
        $rowCount = -1;
        while (fgetcsv($fh) !== false) {
            $rowCount++;
        }
        fclose($fh);

        $dataColumns = array_filter($headers, fn($h) => !in_array($h, $service::META_COLUMNS));

        if ($isAllForms) {
            $allForms = Formie::$plugin->getForms()->getAllForms();

            // Pre-build lookup maps by handle and title
            $formsByHandle = [];
            $formsByTitle = [];
            foreach ($allForms as $f) {
                $formsByHandle[$f->handle] = $f;
                $formsByTitle[$f->title] = $f;
            }

            $formsMap = [];
            $allMappings = [];
            $allFormFields = [];

            foreach ($formNames as $csvFormName) {
                $f = $formsByHandle[$csvFormName] ?? $formsByTitle[$csvFormName] ?? null;
                if ($f) {
                    $formsMap[$csvFormName] = $f;
                    $fields = $f->getCustomFields();
                    $allFormFields[$f->handle] = $fields;
                    $allMappings[$f->handle] = $service->buildAutoMapping($headers, $fields);
                }
            }

            $allFieldOptions = [];
            foreach ($allFormFields as $fields) {
                foreach ($fields as $field) {
                    $allFieldOptions[$field->handle] = $field->label . ' (' . $field->handle . ')';
                }
            }

            $combinedMapping = [];
            foreach ($allMappings as $mapping) {
                foreach ($mapping as $col => $handle) {
                    if (!isset($combinedMapping[$col]) || $combinedMapping[$col] === '') {
                        $combinedMapping[$col] = $handle;
                    }
                }
            }

            return $this->renderTemplate('craft-formie-import/formie-import/mapping', [
                'form' => null,
                'isAllForms' => true,
                'formsMap' => $formsMap,
                'allFormFields' => $allFormFields,
                'allFieldOptions' => $allFieldOptions,
                'formFields' => [],
                'headers' => $headers,
                'dataColumns' => $dataColumns,
                'autoMapping' => $combinedMapping,
                'formNames' => $formNames,
                'rowCount' => $rowCount,
                'tempPath' => $tempPath,
            ]);
        }

        $form = Formie::$plugin->getForms()->getFormByHandle($formHandle);
        if (!$form) {
            Craft::$app->getSession()->setError(Craft::t('craft-formie-import', 'Form not found.'));
            return $this->redirect('craft-formie-import');
        }

        $formFields = $form->getCustomFields();
        $autoMapping = $service->buildAutoMapping($headers, $formFields);

        return $this->renderTemplate('craft-formie-import/formie-import/mapping', [
            'form' => $form,
            'isAllForms' => false,
            'formFields' => $formFields,
            'headers' => $headers,
            'dataColumns' => $dataColumns,
            'autoMapping' => $autoMapping,
            'formNames' => $formNames,
            'rowCount' => $rowCount,
            'tempPath' => $tempPath,
        ]);
    }

    public function actionRun(): Response
    {
        $this->requirePostRequest();

        $formHandle = $this->request->getBodyParam('formHandle');
        $isAllForms = ($formHandle === '_all');
        $tempPath = $this->resolveTempPath($this->request->getBodyParam('tempPath'));
        $uniqueFieldsParam = $this->request->getBodyParam('uniqueFields', []);
        $uniqueFields = is_array($uniqueFieldsParam) ? implode(',', $uniqueFieldsParam) : (string)$uniqueFieldsParam;
        $formNameFilter = $this->request->getBodyParam('formNameFilter', '');
        $skipSpam = (bool)$this->request->getBodyParam('skipSpam', true);
        $dryRun = (bool)$this->request->getBodyParam('dryRun', false);
        $preserveMeta = (bool)$this->request->getBodyParam('preserveMeta', false);
        $mappingData = $this->request->getBodyParam('mapping', []);

        if ($tempPath === null) {
            Craft::$app->getSession()->setError(Craft::t('craft-formie-import', 'CSV file expired. Please upload again.'));
            return $this->redirect('craft-formie-import');
        }

        $service = Plugin::getInstance()->import;

        if ($isAllForms) {
            $allForms = Formie::$plugin->getForms()->getAllForms();
            $formNames = $service->getFormNamesFromCsv($tempPath);

            $formsByHandle = [];
            $formsByTitle = [];
            foreach ($allForms as $f) {
                $formsByHandle[$f->handle] = $f;
                $formsByTitle[$f->title] = $f;
            }

            $formsMap = [];
            foreach ($formNames as $csvFormName) {
                $f = $formsByHandle[$csvFormName] ?? $formsByTitle[$csvFormName] ?? null;
                if ($f) {
                    $formsMap[$csvFormName] = $f;
                }
            }

            $combinedResult = [
                'imported' => 0,
                'skipped' => 0,
                'skippedSpam' => 0,
                'skippedForm' => 0,
                'errors' => 0,
                'errorMessages' => [],
                'warnings' => [],
                'totalRows' => 0,
                'perForm' => [],
            ];

            foreach ($formsMap as $csvFormName => $form) {
                $result = $service->importFromCsv(
                    $tempPath,
                    $form->handle,
                    $mappingData,
                    $uniqueFields,
                    $csvFormName,
                    $skipSpam,
                    $dryRun,
                    ',',
                    $preserveMeta
                );

                $combinedResult['imported'] += $result['imported'];
                $combinedResult['skipped'] += $result['skipped'];
                $combinedResult['skippedSpam'] += $result['skippedSpam'];
                $combinedResult['errors'] += $result['errors'];
                $combinedResult['totalRows'] += $result['totalRows'];
                $combinedResult['errorMessages'] = array_merge($combinedResult['errorMessages'], $result['errorMessages']);
                $combinedResult['warnings'] = array_merge($combinedResult['warnings'], $result['warnings']);
                $combinedResult['perForm'][$csvFormName] = $result;
            }

            if (!$dryRun && file_exists($tempPath)) {
                unlink($tempPath);
            }

            return $this->renderTemplate('craft-formie-import/formie-import/results', [
                'form' => null,
                'isAllForms' => true,
                'formsMap' => $formsMap,
                'result' => $combinedResult,
                'dryRun' => $dryRun,
                'tempPath' => $tempPath,
                'formHandle' => $formHandle,
                'uniqueFields' => $uniqueFields,
                'formNameFilter' => $formNameFilter,
                'skipSpam' => $skipSpam,
                'preserveMeta' => $preserveMeta,
                'mapping' => $mappingData,
            ]);
        }

        $form = Formie::$plugin->getForms()->getFormByHandle($formHandle);
        if (!$form) {
            if (file_exists($tempPath)) {
                unlink($tempPath);
            }
            Craft::$app->getSession()->setError(Craft::t('craft-formie-import', 'Form not found.'));
            return $this->redirect('craft-formie-import');
        }

        $result = $service->importFromCsv(
            $tempPath,
            $formHandle,
            $mappingData,
            $uniqueFields,
            $formNameFilter,
            $skipSpam,
            $dryRun,
            ',',
            $preserveMeta
        );

        if (!$dryRun && file_exists($tempPath)) {
            unlink($tempPath);
        }

        return $this->renderTemplate('craft-formie-import/formie-import/results', [
            'form' => $form,
            'isAllForms' => false,
            'result' => $result,
            'dryRun' => $dryRun,
            'tempPath' => $tempPath,
            'formHandle' => $formHandle,
            'uniqueFields' => $uniqueFields,
            'formNameFilter' => $formNameFilter,
            'skipSpam' => $skipSpam,
            'preserveMeta' => $preserveMeta,
            'mapping' => $mappingData,
        ]);
    }

    /**
     * Returns the real path of an upload written by the mapping step, or null.
     *
     * The path travels through a hidden form field, so it is only trusted when it
     * names a `formie-import-<random>.csv` file sitting directly in Craft's temp
     * folder. Anything else could make the run step read, then delete, another file.
     */
    private function resolveTempPath(mixed $tempPath): ?string
    {
        if (!is_string($tempPath) || !preg_match('/^formie-import-[A-Za-z0-9_-]{16}\.csv$/', basename($tempPath))) {
            return null;
        }

        $realPath = realpath($tempPath);
        $baseTmpPath = realpath(Craft::$app->getPath()->getTempPath());

        if ($realPath === false || $baseTmpPath === false || !is_file($realPath) || dirname($realPath) !== $baseTmpPath) {
            return null;
        }

        return $realPath;
    }

    /**
     * Remove formie-import temp uploads older than one hour. These hold submission
     * PII and are normally unlinked on the run step, but abandoned flows leave them behind.
     */
    private function cleanupStaleTempFiles(): void
    {
        $tempPath = Craft::$app->getPath()->getTempPath();
        $cutoff = time() - 3600;

        foreach (glob($tempPath . '/formie-import-*.csv') ?: [] as $file) {
            if (@filemtime($file) < $cutoff) {
                @unlink($file);
            }
        }
    }
}
