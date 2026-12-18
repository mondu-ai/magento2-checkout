<?php

declare(strict_types=1);

namespace Mondu\Mondu\Model\Request;

use Magento\Framework\HTTP\Client\Curl;
use Mondu\Mondu\Helpers\Request\UrlBuilder;

class Cancel extends CommonRequest implements RequestInterface
{
    /**
     * @var Curl
     */
    protected $curl;

    /**
     * @param Curl $curl
     * @param UrlBuilder $urlBuilder
     */
    public function __construct(Curl $curl, private readonly UrlBuilder $urlBuilder)
    {
        $this->curl = $curl;
    }

    /**
     * Sends a cancellation request to Mondu for the order.
     *
     * Takes the Mondu order uuid as "orderUid" and an optional "cancelation_notes",
     * which Mondu shows with the canceled order.
     *
     * @param array $params
     * @return mixed
     */
    public function request($params)
    {
        $url = $this->urlBuilder->getOrderCancelUrl($params['orderUid']);

        $body = [];
        if (!empty($params['cancelation_notes'])) {
            $body['cancelation_notes'] = (string) $params['cancelation_notes'];
        }

        $resultJson = $this->sendRequestWithParams('post', $url, json_encode($body));

        if ($resultJson) {
            $result = json_decode($resultJson, true);
        }

        return $result ?? null;
    }
}
