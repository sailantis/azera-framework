# Interface: Advised

**Full name:** [Azera\Aop\Advised](../../src/Aop/Advised.php)

Marker interface that opts a class into AOP proxy generation.

The [`ProxyFactory`](Aop_ProxyFactory.md) uses it as a fast-path check: a class that
does not implement it is instantiated directly, with no reflection beyond the
`ReflectionClass` that DI needs anyway. That avoids scanning every method of every
class for advice attributes.

Implement it on any class that has methods with advice attributes:

```php
use Azera\Aop\Advised;

class BillingService implements Advised
{
    #[Transactional]
    public function chargeSubscription(Account $a): void { ... }

    #[Cache(ttl: 300)]
    public function loadProfile(User $u): Profile { ... }
}
```

An interface rather than a class attribute because PHP does not inherit class
attributes: a subclass of an advised class fell out of proxying unless the check
walked the parent chain by hand. `is_a($class, Advised::class, true)` is inherited by
construction. It replaced the `#[Advised]` attribute in 0.8.0.



---

[Back to the Index ⤴](README.md)
