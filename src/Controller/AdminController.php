<?php

declare(strict_types=1);

namespace App\Controller;

use App\Enum\Role;
use App\Repository\ComplimentHistoryRepository;
use App\Repository\SubscriptionRepository;
use App\Service\ComplimentService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;

class AdminController extends AbstractController
{
    public function __construct(
        private string $adminPassword,
        private SubscriptionRepository $subscriptionRepository,
        private ComplimentHistoryRepository $complimentHistoryRepository,
        private EntityManagerInterface $entityManager,
        private ComplimentService $complimentService
    ) {
    }

    #[Route('/admin', name: 'admin_login', methods: ['GET', 'POST'])]
    public function login(Request $request): Response
    {
        $session = $request->getSession();

        // Check if already authenticated
        if ($session->get('admin_authenticated')) {
            return $this->redirectToRoute('admin_dashboard');
        }

        $error = null;

        if ($request->isMethod('POST')) {
            $password = $request->request->get('password');

            if ($password === $this->adminPassword) {
                $session->set('admin_authenticated', true);
                return $this->redirectToRoute('admin_dashboard');
            }

            $error = 'Неверный пароль';
        }

        return $this->render('admin/login.html.twig', [
            'error' => $error,
        ]);
    }

    #[Route('/admin/dashboard', name: 'admin_dashboard')]
    public function dashboard(Request $request): Response
    {
        if (!$this->checkAuth($request)) {
            return $this->redirectToRoute('admin_login');
        }

        $subscriptions = $this->subscriptionRepository->findBy(
            [],
            ['createdAt' => 'DESC']
        );

        $stats = [
            'total' => count($subscriptions),
            'active' => count(array_filter($subscriptions, fn($s) => $s->isActive())),
            'inactive' => count(array_filter($subscriptions, fn($s) => !$s->isActive())),
        ];

        return $this->render('admin/dashboard.html.twig', [
            'subscriptions' => $subscriptions,
            'stats' => $stats,
            'roles' => Role::cases(),
        ]);
    }

    #[Route('/admin/subscription/{id}/toggle', name: 'admin_subscription_toggle', methods: ['POST'])]
    public function toggleSubscription(int $id, Request $request): Response
    {
        if (!$this->checkAuth($request)) {
            return $this->redirectToRoute('admin_login');
        }

        $subscription = $this->subscriptionRepository->find($id);

        if (!$subscription) {
            $this->addFlash('error', 'Подписка не найдена');
            return $this->redirectToRoute('admin_dashboard');
        }

        $subscription->setIsActive(!$subscription->isActive());
        if ($subscription->isActive()) {
            // Плановый отсчёт с завтрашнего дня, чтобы catch-up не сработал сразу
            $subscription->setLastScheduledDate(new \DateTime('today', new \DateTimeZone('Europe/Moscow')));
        }
        $this->entityManager->flush();

        $status = $subscription->isActive() ? 'активирована' : 'деактивирована';
        $this->addFlash('success', "Подписка {$status}");

        return $this->redirectToRoute('admin_dashboard');
    }

    #[Route('/admin/subscription/{id}/delete', name: 'admin_subscription_delete', methods: ['POST'])]
    public function deleteSubscription(int $id, Request $request): Response
    {
        if (!$this->checkAuth($request)) {
            return $this->redirectToRoute('admin_login');
        }

        $subscription = $this->subscriptionRepository->find($id);

        if (!$subscription) {
            $this->addFlash('error', 'Подписка не найдена');
            return $this->redirectToRoute('admin_dashboard');
        }

        $this->entityManager->remove($subscription);
        $this->entityManager->flush();

        $this->addFlash('success', 'Подписка удалена');

        return $this->redirectToRoute('admin_dashboard');
    }

    #[Route('/admin/subscription/{id}/update-times', name: 'admin_subscription_update_times', methods: ['POST'])]
    public function updateSubscriptionTimes(int $id, Request $request): Response
    {
        if (!$this->checkAuth($request)) {
            return $this->redirectToRoute('admin_login');
        }

        $subscription = $this->subscriptionRepository->find($id);

        if (!$subscription) {
            $this->addFlash('error', 'Подписка не найдена');
            return $this->redirectToRoute('admin_dashboard');
        }

        $weekdayTime = $request->request->get('weekday_time');
        $weekendTime = $request->request->get('weekend_time');
        $role = $request->request->get('role');
        $historyContextSize = $request->request->get('history_context_size');

        try {
            if ($weekdayTime) {
                $subscription->setWeekdayTime(new \DateTime($weekdayTime));
            }
            if ($weekendTime) {
                $subscription->setWeekendTime(new \DateTime($weekendTime));
            }
            if ($role && Role::tryFrom($role) !== null) {
                $subscription->setRole($role);
            }
            if ($historyContextSize !== null && $historyContextSize !== '') {
                $subscription->setHistoryContextSize((int) $historyContextSize);
            }

            $profileNotes = trim((string) $request->request->get('profile_notes', ''));
            $subscription->setProfileNotes($profileNotes !== '' ? $profileNotes : null);

            $birthday = $request->request->get('birthday');
            $subscription->setBirthday($birthday ? new \DateTime($birthday) : null);

            $subscription->setWeekendEnabled($request->request->has('weekend_enabled'));

            $this->entityManager->flush();
            $this->addFlash('success', 'Настройки обновлены');
        } catch (\Exception $e) {
            $this->addFlash('error', 'Ошибка при обновлении настроек');
        }

        return $this->redirectToRoute('admin_dashboard');
    }

    #[Route('/admin/subscription/{id}/history', name: 'admin_subscription_history')]
    public function subscriptionHistory(int $id, Request $request): Response
    {
        if (!$this->checkAuth($request)) {
            return $this->redirectToRoute('admin_login');
        }

        $subscription = $this->subscriptionRepository->find($id);

        if (!$subscription) {
            $this->addFlash('error', 'Подписка не найдена');
            return $this->redirectToRoute('admin_dashboard');
        }

        $history = $this->complimentHistoryRepository->findBy(
            ['subscription' => $subscription],
            ['sentAt' => 'DESC']
        );

        return $this->render('admin/history.html.twig', [
            'subscription' => $subscription,
            'history' => $history,
        ]);
    }

    #[Route('/admin/subscription/{id}/send-compliment', name: 'admin_subscription_send_compliment', methods: ['POST'])]
    public function sendCompliment(int $id, Request $request): Response
    {
        if (!$this->checkAuth($request)) {
            return $this->redirectToRoute('admin_login');
        }

        $subscription = $this->subscriptionRepository->find($id);

        if (!$subscription) {
            $this->addFlash('error', 'Подписка не найдена');
            return $this->redirectToRoute('admin_dashboard');
        }

        try {
            $this->complimentService->sendToTelegram($subscription);

            $firstName = $subscription->getTelegramFirstName();
            $this->addFlash('success', "Комплимент отправлен для {$firstName}!");
        } catch (\Exception $e) {
            $this->addFlash('error', 'Ошибка: ' . $e->getMessage());
        }

        return $this->redirectToRoute('admin_dashboard');
    }

    #[Route('/admin/logout', name: 'admin_logout')]
    public function logout(Request $request): Response
    {
        $request->getSession()->remove('admin_authenticated');
        return $this->redirectToRoute('admin_login');
    }

    private function checkAuth(Request $request): bool
    {
        return $request->getSession()->get('admin_authenticated', false);
    }
}
