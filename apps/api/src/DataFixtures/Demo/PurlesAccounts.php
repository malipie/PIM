<?php

declare(strict_types=1);

namespace App\DataFixtures\Demo;

use App\Channel\Domain\Entity\TenantLocale;
use App\Identity\Domain\Entity\Role;
use App\Identity\Domain\Entity\User;
use App\Identity\Domain\Rbac\RbacMatrix;
use App\Identity\Domain\Repository\PermissionRepositoryInterface;
use App\Identity\Domain\Repository\RoleRepositoryInterface;
use App\Shared\Domain\Tenant;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final readonly class PurlesAccounts
{
    /** @var list<string> */
    private const array DEMO_PERMISSIONS = [
        'categories.view',
        'exports.run',
        'exports.view_own',
        'multimedia.add_edit_any',
        'multimedia.add_edit_own',
        'multimedia.view',
        'object.edit',
        'object.export',
        'object.view',
        'products.edit',
        'products.view',
    ];

    public function __construct(
        private EntityManagerInterface $em,
        private RoleRepositoryInterface $roles,
        private PermissionRepositoryInterface $permissions,
        private UserPasswordHasherInterface $hasher,
    ) {
    }

    /** Configure the Polish workspace and create two tenant-scoped accounts without sending invitations. */
    public function seed(Tenant $tenant): void
    {
        $passwords = [];
        foreach (['operator', 'demo'] as $account) {
            $secret = getenv('PIM_PURLES_'.strtoupper($account).'_PASSWORD');
            if (!\is_string($secret) || \strlen($secret) < 16) {
                throw new RuntimeException(\sprintf('Brak hasła (minimum 16 znaków) dla konta %s.', $account));
            }
            $passwords[$account] = $secret;
        }
        if ($passwords['operator'] === $passwords['demo']) {
            throw new RuntimeException('Konta operatora i demo wymagają osobnych haseł.');
        }

        $this->em->wrapInTransaction(function () use ($tenant, $passwords): void {
            if ('Purles' === $tenant->getName()) {
                $tenant->rename('Purlés');
            }
            $locales = $this->em->getRepository(TenantLocale::class)->findBy(['tenant' => $tenant]);
            $hasPolishDefault = false;
            foreach ($locales as $locale) {
                if ('pl_PL' === $locale->getLocale()->getCode()) {
                    $hasPolishDefault = $locale->isDefault() && $locale->isActive();
                } elseif ($locale->isActive()) {
                    $locale->deactivate();
                }
            }
            if (!$hasPolishDefault) {
                throw new RuntimeException('Najpierw skonfiguruj pl_PL jako domyślną lokalizację tenanta.');
            }

            $operator = $this->roles->findGlobalByCode(RbacMatrix::ROLE_SUPER_ADMIN)
                ?? throw new RuntimeException('Brakuje roli operatora z bootstrapu.');
            $demo = $this->roles->findByCode('purles_demo_editor', $tenant);
            if (null === $demo) {
                $demo = new Role('purles_demo_editor', 'Edycja katalogu demonstracyjnego Purlés', $tenant);
                $demo->setAgentAutonomy('off');
                foreach (self::DEMO_PERMISSIONS as $code) {
                    $demo->getPermissions()->add($this->permissions->findByCode($code)
                        ?? throw new RuntimeException(\sprintf('Brakuje uprawnienia %s.', $code)));
                }
                $this->em->persist($demo);
            } else {
                $codes = [];
                foreach ($demo->getPermissions() as $permission) {
                    $codes[] = $permission->getCode();
                }
                sort($codes);
                if (self::DEMO_PERMISSIONS !== $codes || 'off' !== $demo->getAgentAutonomy()) {
                    throw new RuntimeException('Istniejąca rola demo ma inny zestaw uprawnień.');
                }
            }

            foreach (['operator' => $operator, 'demo' => $demo] as $account => $role) {
                $email = $account.'@purles.example';
                $user = $this->em->getRepository(User::class)->findOneBy(['tenant' => $tenant, 'email' => $email]);
                if (null !== $user) {
                    $assigned = $user->getAssignedRoles();
                    $roleCodes = array_values($assigned->map(static fn (Role $assignment): string => $assignment->getCode())->toArray());
                    sort($roleCodes);
                    $bootstrapOwner = 'operator' === $account && ['super_admin', 'tenant_owner'] === $roleCodes;
                    if (
                        !$user->isActive()
                        || (1 !== $assigned->count() && !$bootstrapOwner)
                        || !$assigned->contains($role)
                        || !$this->hasher->isPasswordValid($user, $passwords[$account])
                    ) {
                        throw new RuntimeException(\sprintf('Istniejące konto %s ma inną konfigurację.', $email));
                    }
                    continue;
                }

                $user = new User($tenant, $email, '');
                $user->changePassword($this->hasher->hashPassword($user, $passwords[$account]));
                $user->addRole($role);
                $this->em->persist($user);
            }
        });
    }
}
