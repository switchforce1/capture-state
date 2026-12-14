<?php

declare(strict_types=1);

namespace App\Controller;

use App\Mailer\ContactMailer;
use App\Translation\TranslatesMessages;
use App\Translation\UserRuntimeException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Contact form, for every visitor: a valid email address is required to be answered. */
final class ContactController extends AbstractController
{
  use TranslatesMessages;

  #[Route('/contact', name: 'contact', methods: ['GET', 'POST'])]
  public function index(Request $request, ContactMailer $mailer): Response
  {
    $values = ['name' => '', 'email' => '', 'message' => ''];
    $errors = [];
    $error = null;
    if ($request->isMethod('POST')) {
      if (!$this->isCsrfTokenValid('contact', $request->request->getString('_token'))) {
        throw $this->createAccessDeniedException();
      }
      ['values' => $values, 'errors' => $errors] = ContactMailer::validate(
        $request->request->getString('name'),
        $request->request->getString('email'),
        $request->request->getString('message'),
      );
      // A field hidden to people: filled in, the message comes from a robot and is dropped quietly.
      $robot = $request->request->getString('website') !== '';
      if ($errors === []) {
        try {
          if (!$robot) {
            $mailer->send($values, $request->getClientIp());
          }
          $this->flash('contact_sent', 'contact.sent');

          return $this->redirectToRoute('contact', status: Response::HTTP_SEE_OTHER);
        } catch (UserRuntimeException $exception) {
          $error = $this->errorMessage($exception);
        }
      }
    }

    $response = $this->render('security/contact.html.twig', [
      'values' => $values,
      'errors' => array_map(fn (string $key): string => $this->trans($key, [
        'max' => $key === 'contact.name_too_long' ? ContactMailer::MAX_NAME_LENGTH : ContactMailer::MAX_MESSAGE_LENGTH,
        'min' => ContactMailer::MIN_MESSAGE_LENGTH,
      ]), $errors),
      'error' => $error,
      'available' => $mailer->isAvailable(),
      'limits' => [
        'name' => ContactMailer::MAX_NAME_LENGTH,
        'email' => ContactMailer::MAX_EMAIL_LENGTH,
        'message_min' => ContactMailer::MIN_MESSAGE_LENGTH,
        'message_max' => ContactMailer::MAX_MESSAGE_LENGTH,
      ],
    ]);
    if ($errors !== [] || $error !== null) {
      $response->setStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    return $response;
  }
}
