import type { ShopOffer } from '@/types/shop';

export function purchaseShortfall(price: number, balance: number): number {
    return Math.max(0, price - balance);
}

export function shopPurchaseRestriction(offer: ShopOffer, balance: number) {
    if (offer.soldOut || (offer.stock !== null && offer.stock < 1)) {
        return { reason: 'stock' } as const;
    }
    if (
        offer.purchaseLimit != null &&
        (offer.purchasedThisPeriod ?? 0) >= offer.purchaseLimit
    ) {
        return { reason: 'limit' } as const;
    }
    const shortfall = purchaseShortfall(offer.price, balance);
    return shortfall > 0 ? ({ reason: 'funds', shortfall } as const) : null;
}
