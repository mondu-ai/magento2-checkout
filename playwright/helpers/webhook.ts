import * as crypto from 'crypto'
import { APIRequestContext } from '@playwright/test'

const MAGENTO_URL = process.env.MAGENTO_URL || ''
const WEBHOOK_URL = `${MAGENTO_URL.replace(/\/$/, '')}/mondu/webhooks/index`

function sign(payload: object, secret: string): string {
  return crypto
    .createHmac('sha256', secret)
    .update(JSON.stringify(payload))
    .digest('hex')
}

export async function sendWebhook(
  request: APIRequestContext,
  topic: string,
  payload: object,
  webhookSecret: string = process.env.WEBHOOK_SECRET || ''
) {
  const signature = sign(payload, webhookSecret)
  const response = await request.post(WEBHOOK_URL, {
    headers: {
      'Content-Type': 'application/json',
      'X-Mondu-Signature': signature,
      'X-Mondu-Topic': topic,
    },
    data: JSON.stringify(payload),
  })
  return response
}

// Flat structure matching what the PHP webhook handler reads:
// $params['order_uuid'], $params['external_reference_id'], $params['order_state']

export function buildOrderPendingPayload(orderUuid: string, externalRefId: string) {
  return {
    topic: 'order/pending',
    order_uuid: orderUuid,
    external_reference_id: externalRefId,
    order_state: 'pending',
  }
}

export function buildOrderAuthorizedPayload(orderUuid: string, externalRefId: string) {
  return {
    topic: 'order/authorized',
    order_uuid: orderUuid,
    external_reference_id: externalRefId,
    order_state: 'authorized',
  }
}

export function buildOrderConfirmedPayload(
  orderUuid: string,
  externalRefId: string,
  iban: string = 'DE89370400440532013000'
) {
  return {
    topic: 'order/confirmed',
    order_uuid: orderUuid,
    external_reference_id: externalRefId,
    order_state: 'confirmed',
    bank_account: {
      iban,
      bic: 'COBADEFFXXX',
      account_holder: 'Mondu GmbH',
    },
  }
}

export function buildOrderDeclinedPayload(
  orderUuid: string,
  externalRefId: string,
  reason: string = 'risk_policy'
) {
  return {
    topic: 'order/declined',
    order_uuid: orderUuid,
    external_reference_id: externalRefId,
    order_state: 'declined',
    reason,
  }
}

// Buyer webhooks carry their data nested in "buyer", as Mondu documents them.

export type BuyerStateTopic = 'buyer/accepted' | 'buyer/pending' | 'buyer/declined'

export function buildBuyerStatePayload(
  topic: BuyerStateTopic,
  externalRefId: string,
  buyerUuid: string,
  companyName: string = 'Test Company GmbH'
) {
  return {
    topic,
    buyer: {
      uuid: buyerUuid,
      state: topic.split('/')[1],
      external_reference_id: externalRefId,
      company_name: companyName,
      first_name: 'Test',
      last_name: 'Buyer',
      legal_form: 'gmbh',
    },
  }
}

// Mondu sends the amounts of buyer/limit_updated as strings.
export function buildBuyerLimitUpdatedPayload(
  externalRefId: string,
  buyerUuid: string,
  limits: { purchasingLimitCents: number; balanceCents: number; maxPurchaseValueCents: number },
  eligibleTerms?: Array<{ payment_method: string; net_terms: number[] }>
) {
  return {
    topic: 'buyer/limit_updated',
    buyer: {
      uuid: buyerUuid,
      external_reference_id: externalRefId,
      purchasing_limit_cents: String(limits.purchasingLimitCents),
      balance_cents: String(limits.balanceCents),
      max_purchase_value_cents: String(limits.maxPurchaseValueCents),
      max_collections_state: 'none',
      ...(eligibleTerms ? { eligible_terms: eligibleTerms } : {}),
    },
  }
}
