<?php
/*
 * Copyright © 2026 Studio Raz. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace SR\PageBuilder\Plugin\Result;

use Laminas\Http\Header\HeaderInterface;
use Magento\Framework\App\Request\Http as RequestHttp;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\Response\Http as ResponseHttp;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\Controller\ResultInterface;
use Psr\Log\LoggerInterface;
use SR\PageBuilder\Model\FaqSchemaExtractor;

class InjectFaqSchemaPlugin
{
    protected FaqSchemaExtractor $faqSchemaExtractor;
    protected RequestInterface $request;
    protected LoggerInterface $logger;
    protected array $allowedActions = [];

    /**
     * @param FaqSchemaExtractor $faqSchemaExtractor
     * @param RequestInterface $request
     * @param LoggerInterface $logger
     * @param array $allowedActions
     */
    public function __construct(
        FaqSchemaExtractor $faqSchemaExtractor,
        RequestInterface $request,
        LoggerInterface $logger,
        array $allowedActions = []
    ) {
        $this->allowedActions = $allowedActions;
        $this->logger = $logger;
        $this->request = $request;
        $this->faqSchemaExtractor = $faqSchemaExtractor;
    }

    /**
     * Post-process response to inject FAQPage JSON-LD before FPC caches it.
     *
     * @param ResultInterface $subject
     * @param ResultInterface $result
     * @param ResponseInterface $response
     * @return ResultInterface
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function afterRenderResult(
        ResultInterface $subject,
        ResultInterface $result,
        ResponseInterface $response
    ): ResultInterface {
        try {
            if (!$this->isApplicable($response)) {
                return $result;
            }

            $body = (string) $response->getBody();
            if ($body === '') {
                return $result;
            }

            $modifiedBody = $this->faqSchemaExtractor->processHtml($body);
            if ($modifiedBody !== $body) {
                $response->setBody($modifiedBody);
            }
        } catch (\Throwable $e) {
            $this->logger->error(
                'Failed to inject FAQPage JSON-LD structured data.',
                ['exception' => $e]
            );
        }

        return $result;
    }

    /**
     * Determine whether FAQ schema processing applies to the request and response.
     *
     * @param ResponseInterface $response
     * @return bool
     */
    private function isApplicable(ResponseInterface $response): bool
    {
        if (!$response instanceof ResponseHttp) {
            return false;
        }

        if (!$this->request instanceof RequestHttp
            || !$this->request->isGet()
            || $this->request->isXmlHttpRequest()
        ) {
            return false;
        }

        if ($response->getHttpResponseCode() !== 200) {
            return false;
        }

        $contentType = $response->getHeader('Content-Type');
        if ($contentType instanceof HeaderInterface
            && stripos($contentType->getFieldValue(), 'text/html') === false
        ) {
            return false;
        }

        $allowed = array_filter($this->allowedActions);

        return $allowed === []
            || in_array($this->request->getFullActionName(), $allowed, true);
    }
}
