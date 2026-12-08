(() => {
  const widget = document.querySelector("[data-chat-widget]");
  if (!widget) return;

  const apiUrl = widget.dataset.api;
  const csrfToken = widget.dataset.csrfToken;
  const toggleButton = widget.querySelector("[data-chat-toggle]");
  const badge = widget.querySelector("[data-chat-unread-badge]");
  const panel = widget.querySelector("[data-chat-panel]");
  const closeButton = widget.querySelector("[data-chat-close]");
  const backButton = widget.querySelector("[data-chat-back]");
  const title = widget.querySelector("[data-chat-title]");
  const subtitle = widget.querySelector("[data-chat-subtitle]");
  const contactsView = widget.querySelector("[data-chat-contacts-view]");
  const contactsStatus = widget.querySelector("[data-chat-contacts-status]");
  const contactsList = widget.querySelector("[data-chat-contacts]");
  const conversationView = widget.querySelector("[data-chat-conversation]");
  const messagesList = widget.querySelector("[data-chat-messages]");
  const conversationStatus = widget.querySelector("[data-chat-conversation-status]");
  const form = widget.querySelector("[data-chat-form]");
  const messageInput = widget.querySelector("[data-chat-message]");
  const sendButton = widget.querySelector("[data-chat-send]");
  const allowedContactRoles = new Set([
    "guidancecounsellor",
    "guidancecounselor",
    "teacher",
    "student",
    "member",
  ]);

  let isOpen = false;
  let activeContact = null;
  let isSending = false;
  let lastMessageKey = "";

  const setStatus = (element, text) => {
    if (element) element.textContent = text || "";
  };

  const isAllowedContact = (contact) => {
    const role = String(contact.user_type || "")
      .toLowerCase()
      .replace(/[ \-_]/g, "");
    return allowedContactRoles.has(role);
  };

  const contactRoleLabel = (contact) => {
    const role = String(contact.user_type || "")
      .toLowerCase()
      .replace(/[ \-_]/g, "");
    if (role === "guidancecounsellor" || role === "guidancecounselor") {
      return "Guidance Counsellor";
    }
    if (role === "teacher") return "Teacher";
    if (role === "student" || role === "member") return "Student";
    return String(contact.user_type || "Member");
  };

  const updateBadge = (count) => {
    const unreadCount = Math.max(0, Number(count) || 0);
    if (!badge) return;

    badge.textContent = unreadCount > 99 ? "99+" : String(unreadCount);
    badge.hidden = unreadCount === 0;
    toggleButton.setAttribute(
      "aria-label",
      unreadCount > 0 ? `Open messages, ${unreadCount} unread` : "Open messages"
    );
  };

  const request = async (url, options) => {
    const requestHeaders = new Headers(options && options.headers ? options.headers : {});
    requestHeaders.set("Accept", "application/json");
    const response = await fetch(url, {
      ...options,
      cache: "no-store",
      headers: requestHeaders,
    });
    const data = await response.json();
    if (!response.ok || !data.ok) {
      throw new Error(data.error || "Chat could not be loaded.");
    }
    return data;
  };

  const renderContacts = (contacts) => {
    contactsList.replaceChildren();
    if (!contacts.length) {
      setStatus(contactsStatus, "No contacts are available right now.");
      return;
    }
    setStatus(contactsStatus, "");

    contacts.forEach((contact) => {
      const card = document.createElement("button");
      card.type = "button";
      card.className = "floating-chat-contact";
      card.dataset.contactId = String(contact.user_id);
      card.dataset.contactName = contact.name || "User";
      card.dataset.contactOnline = contact.online ? "true" : "false";

      const avatar = document.createElement("span");
      avatar.className = "floating-chat-avatar";
      if (contact.avatar) {
        const image = document.createElement("img");
        image.src = contact.avatar;
        image.alt = "";
        avatar.appendChild(image);
      } else {
        avatar.textContent = (contact.name || "U").trim().charAt(0).toUpperCase() || "U";
      }

      const details = document.createElement("span");
      details.className = "floating-chat-contact-details";
      const name = document.createElement("span");
      name.className = "floating-chat-contact-name";
      name.textContent = contact.name || "User";
      const meta = document.createElement("span");
      meta.className = "floating-chat-contact-meta";
      const status = document.createElement("span");
      status.className = contact.online ? "floating-chat-status is-online" : "floating-chat-status";
      status.textContent = contact.online ? "● Active" : "● Offline";
      const role = document.createElement("span");
      role.className = "floating-chat-contact-role";
      role.textContent = `• ${contactRoleLabel(contact)}`;
      meta.append(status, role);
      details.append(name, meta);
      card.append(avatar, details);

      if (Number(contact.unread_count) > 0) {
        const unread = document.createElement("span");
        unread.className = "floating-chat-contact-badge";
        unread.textContent = Number(contact.unread_count) > 99 ? "99+" : String(contact.unread_count);
        unread.setAttribute("aria-label", `${contact.unread_count} unread messages`);
        card.appendChild(unread);
      }
      contactsList.appendChild(card);
    });
  };

  const loadContacts = async () => {
    try {
      const data = await request(`${apiUrl}?action=contacts`);
      updateBadge(data.unread_total);
      const contacts = Array.isArray(data.contacts)
        ? data.contacts.filter(isAllowedContact)
        : [];
      renderContacts(contacts);
      return contacts;
    } catch (error) {
      setStatus(contactsStatus, error.message);
      return null;
    }
  };

  const formatMessageTime = (value) => {
    const date = new Date(String(value).replace(" ", "T"));
    if (Number.isNaN(date.getTime())) return String(value || "");
    return date.toLocaleTimeString([], { hour: "numeric", minute: "2-digit" });
  };

  const renderMessages = (messages) => {
    const atBottom =
      messagesList.scrollHeight - messagesList.scrollTop - messagesList.clientHeight < 48;
    messagesList.replaceChildren();

    if (!messages.length) {
      const empty = document.createElement("p");
      empty.className = "floating-chat-empty";
      empty.textContent = "No messages yet. Say hello!";
      messagesList.appendChild(empty);
      return;
    }

    messages.forEach((message) => {
      const bubble = document.createElement("article");
      bubble.className = Number(message.sender_id) === Number(widget.dataset.userId)
        ? "floating-chat-message is-sent"
        : "floating-chat-message is-received";
      const content = document.createElement("p");
      content.className = "floating-chat-message-text";
      content.textContent = message.message || "";
      const time = document.createElement("time");
      time.className = "floating-chat-message-time";
      time.textContent = formatMessageTime(message.sent_at);
      bubble.append(content, time);
      messagesList.appendChild(bubble);
    });

    if (atBottom) messagesList.scrollTop = messagesList.scrollHeight;
  };

  const loadMessages = async () => {
    if (!activeContact || !isOpen) return;
    const contactId = activeContact.id;
    try {
      const data = await request(
        `${apiUrl}?action=messages&user_id=${encodeURIComponent(contactId)}`
      );
      if (!isOpen || !activeContact || activeContact.id !== contactId) return;
      const messages = Array.isArray(data.messages) ? data.messages : [];
      const messageKey = messages.length
        ? `${messages.length}:${messages[messages.length - 1].message_id}`
        : "empty";
      if (messageKey !== lastMessageKey) {
        lastMessageKey = messageKey;
        renderMessages(messages);
      }
      setStatus(conversationStatus, "");
    } catch (error) {
      setStatus(conversationStatus, error.message);
    }
  };

  const showContacts = () => {
    activeContact = null;
    lastMessageKey = "";
    backButton.hidden = true;
    title.textContent = "Messages";
    subtitle.textContent = "H.O.P.E. Support Chat";
    conversationView.hidden = true;
    contactsView.hidden = false;
    contactsView.classList.remove("floating-chat-view-enter");
    void contactsView.offsetWidth;
    contactsView.classList.add("floating-chat-view-enter");
    setStatus(conversationStatus, "");
    loadContacts();
  };

  const showConversation = async (contact) => {
    activeContact = contact;
    lastMessageKey = "";
    backButton.hidden = false;
    title.textContent = contact.name;
    subtitle.textContent = contact.online ? "Active now" : "Offline";
    contactsView.hidden = true;
    conversationView.hidden = false;
    conversationView.classList.remove("floating-chat-view-enter");
    void conversationView.offsetWidth;
    conversationView.classList.add("floating-chat-view-enter");
    messagesList.replaceChildren();
    setStatus(conversationStatus, "Loading messages...");
    await loadMessages();
    await loadContacts();
    messageInput.focus();
  };

  const openPanel = async (targetContactId = 0) => {
    isOpen = true;
    panel.hidden = false;
    toggleButton.setAttribute("aria-expanded", "true");
    if (targetContactId > 0) {
      activeContact = null;
      lastMessageKey = "";
      backButton.hidden = true;
      title.textContent = "Messages";
      subtitle.textContent = "H.O.P.E. Support Chat";
      conversationView.hidden = true;
      contactsView.hidden = false;
    }
    const contacts = await loadContacts();
    if (targetContactId > 0 && contacts) {
      const contact = contacts.find((item) => Number(item.user_id) === targetContactId);
      if (contact) {
        await showConversation({
          id: targetContactId,
          name: contact.name || "User",
          online: Boolean(contact.online),
        });
      } else {
        setStatus(contactsStatus, "That contact is not available.");
      }
    } else if (activeContact) {
      loadMessages();
    }
  };

  const closePanel = () => {
    isOpen = false;
    panel.hidden = true;
    toggleButton.setAttribute("aria-expanded", "false");
    toggleButton.focus();
  };

  toggleButton.addEventListener("click", () => {
    if (isOpen) closePanel();
    else openPanel();
  });
  closeButton.addEventListener("click", closePanel);
  backButton.addEventListener("click", showContacts);

  contactsList.addEventListener("click", (event) => {
    const card = event.target.closest("[data-contact-id]");
    if (!card) return;
    const id = Number(card.dataset.contactId);
    if (id > 0) {
      showConversation({
        id,
        name: card.dataset.contactName || "User",
        online: card.dataset.contactOnline === "true",
      });
    }
  });

  document.addEventListener("click", (event) => {
    const trigger = event.target instanceof Element ? event.target.closest("[data-open-chat]") : null;
    if (!trigger) return;
    event.preventDefault();
    const targetContactId = Number(trigger.dataset.chatContactId || 0);
    if (targetContactId > 0 || !isOpen) openPanel(targetContactId);
  });

  document.addEventListener("keydown", (event) => {
    if (event.key === "Escape" && isOpen) closePanel();
  });

  form.addEventListener("submit", async (event) => {
    event.preventDefault();
    const text = messageInput.value.trim();
    if (!text || !activeContact || isSending) return;

    const contactId = activeContact.id;
    isSending = true;
    sendButton.disabled = true;
    setStatus(conversationStatus, "Sending...");
    try {
      const body = new URLSearchParams({
        user_id: String(contactId),
        message: text,
        csrf_token: csrfToken,
      });
      await request(`${apiUrl}?action=send`, {
        method: "POST",
        body,
        headers: { "Content-Type": "application/x-www-form-urlencoded;charset=UTF-8" },
      });
      if (activeContact && activeContact.id === contactId) {
        messageInput.value = "";
        setStatus(conversationStatus, "Message sent.");
        await loadMessages();
      }
      await loadContacts();
    } catch (error) {
      setStatus(conversationStatus, error.message);
    } finally {
      isSending = false;
      sendButton.disabled = false;
      if (isOpen) messageInput.focus();
    }
  });

  messageInput.addEventListener("keydown", (event) => {
    if (event.key === "Enter" && !event.shiftKey) {
      event.preventDefault();
      form.requestSubmit();
    }
  });

  window.setInterval(() => {
    if (document.hidden) return;
    loadContacts();
    if (isOpen && activeContact) loadMessages();
  }, 5000);

  loadContacts();
})();
