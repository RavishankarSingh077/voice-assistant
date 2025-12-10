/**
 * Voice Assistant JavaScript
 */
var VoiceAssistant = {
    container: null,
    toggleBtn: null,
    messagesContainer: null,
    input: null,
    sendBtn: null,
    micBtn: null,
    listeningIndicator: null,
    isOpen: false,
    isListening: false,
    recognition: null,

    init: function() {
        this.container = document.getElementById('voice-assistant-container');
        this.toggleBtn = document.getElementById('voice-toggle-btn');
        this.messagesContainer = document.getElementById('voice-messages');
        this.input = document.getElementById('voice-input');
        this.sendBtn = document.getElementById('voice-send-btn');
        this.micBtn = document.getElementById('voice-mic-btn');
        this.listeningIndicator = document.getElementById('voice-listening-indicator');
        const closeBtn = document.getElementById('voice-close-btn');

        if (!this.container || !this.toggleBtn) {
            console.error('Voice Assistant elements not found');
            return;
        }

        // Initialize Speech Recognition
        this.initSpeechRecognition();

        // Toggle voice assistant
        if (this.toggleBtn) {
            this.toggleBtn.addEventListener('click', () => this.toggle());
        }

        // Close button
        if (closeBtn) {
            closeBtn.addEventListener('click', () => this.toggle());
        }

        // Send message
        if (this.sendBtn) {
            this.sendBtn.addEventListener('click', () => this.sendMessage());
        }

        // Voice button
        if (this.micBtn) {
            this.micBtn.addEventListener('click', () => this.toggleVoiceRecording());
        }

        // Enter key to send
        if (this.input) {
            this.input.addEventListener('keypress', (e) => {
                if (e.key === 'Enter') {
                    this.sendMessage();
                }
            });
        }
    },

    initSpeechRecognition: function() {
        // Check if browser supports Speech Recognition
        const SpeechRecognition = window.SpeechRecognition || window.webkitSpeechRecognition;
        
        if (!SpeechRecognition) {
            console.warn('Speech Recognition not supported in this browser');
            if (this.micBtn) {
                this.micBtn.style.display = 'none';
            }
            return;
        }

        this.recognition = new SpeechRecognition();
        this.recognition.continuous = false;
        this.recognition.interimResults = false;
        this.recognition.lang = 'en-US';

        this.recognition.onstart = () => {
            this.isListening = true;
            this.showListeningIndicator();
            if (this.micBtn) {
                this.micBtn.style.background = '#28a745';
                const icon = this.micBtn.querySelector('#voice-mic-icon');
                if (icon) {
                    icon.className = 'fi fi-tr-limit-hand';
                }
                // Show listening dot
                const listeningDot = document.getElementById('voice-listening-dot');
                if (listeningDot) {
                    listeningDot.style.display = 'block';
                }
            }
            const toggleIcon = document.getElementById('voice-toggle-icon');
            if (toggleIcon) {
                toggleIcon.style.animation = 'pulse 1.5s infinite';
                toggleIcon.style.color = '#ff4444';
            }
        };

        this.recognition.onresult = (event) => {
            const transcript = event.results[0][0].transcript;
            if (this.input) {
                this.input.value = transcript;
            }
            this.stopListening();
            // Auto-send after getting transcript
            setTimeout(() => this.sendMessage(), 500);
        };

        this.recognition.onerror = (event) => {
            console.error('Speech recognition error:', event.error);
            this.stopListening();
            if (event.error === 'no-speech') {
                this.addMessage('No speech detected. Please try again.', 'bot');
            } else {
                this.addMessage('Voice recognition error. Please try typing instead.', 'bot');
            }
        };

        this.recognition.onend = () => {
            this.stopListening();
        };
    },

    toggleVoiceRecording: function() {
        if (!this.recognition) {
            this.addMessage('Voice recognition is not supported in your browser. Please type your question.', 'bot');
            return;
        }

        if (this.isListening) {
            this.stopListening();
        } else {
            this.startListening();
        }
    },

    startListening: function() {
        if (this.recognition && !this.isListening) {
            try {
                this.recognition.start();
            } catch (e) {
                console.error('Error starting recognition:', e);
            }
        }
    },

    stopListening: function() {
        if (this.recognition && this.isListening) {
            try {
                this.recognition.stop();
            } catch (e) {
                // Ignore errors when stopping
            }
        }
        this.isListening = false;
        this.hideListeningIndicator();
        if (this.micBtn) {
            this.micBtn.style.background = '#dc3545';
            const icon = this.micBtn.querySelector('#voice-mic-icon');
            if (icon) {
                icon.className = 'fi fi-rr-microphone';
            }
            // Hide listening dot
            const listeningDot = document.getElementById('voice-listening-dot');
            if (listeningDot) {
                listeningDot.style.display = 'none';
            }
        }
        const toggleIcon = document.getElementById('voice-toggle-icon');
        if (toggleIcon) {
            toggleIcon.style.animation = 'none';
            toggleIcon.style.color = 'white';
        }
    },

    showListeningIndicator: function() {
        if (this.listeningIndicator) {
            this.listeningIndicator.style.display = 'block';
        }
    },

    hideListeningIndicator: function() {
        if (this.listeningIndicator) {
            this.listeningIndicator.style.display = 'none';
        }
    },

    toggle: function() {
        this.isOpen = !this.isOpen;
        if (this.container) {
            this.container.style.display = this.isOpen ? 'flex' : 'none';
        }
        if (this.toggleBtn) {
            this.toggleBtn.style.display = this.isOpen ? 'none' : 'flex';
        }
        
        if (this.isOpen && this.input) {
            this.input.focus();
        }
    },

    sendMessage: function() {
        const message = this.input ? this.input.value.trim() : '';
        
        if (!message) {
            return;
        }

        // Add user message to chat
        this.addMessage(message, 'user');

        // Clear input
        if (this.input) {
            this.input.value = '';
        }

        // Show typing indicator
        this.showTyping();

        // Send to server - use get_uri if available, otherwise construct URL
        let requestUrl;
        if (typeof get_uri !== 'undefined') {
            requestUrl = get_uri('chatbot/process_message');
        } else if (typeof AppHelper !== 'undefined' && AppHelper.baseUrl) {
            // Ensure baseUrl ends with / and add index.php if needed
            let baseUrl = AppHelper.baseUrl;
            if (!baseUrl.endsWith('/')) {
                baseUrl += '/';
            }
            // Check if baseUrl already contains index.php
            if (baseUrl.indexOf('index.php') === -1) {
                requestUrl = baseUrl + 'index.php/chatbot/process_message';
            } else {
                requestUrl = baseUrl + 'chatbot/process_message';
            }
        } else {
            requestUrl = window.location.origin + '/index.php/chatbot/process_message';
        }
        
        console.log('Chatbot request URL:', requestUrl); // Debug log
        
        $.ajax({
            url: requestUrl,
            type: 'POST',
            data: {
                message: message
            },
            dataType: 'json',
            headers: {
                'X-Requested-With': 'XMLHttpRequest'
            },
            success: (response) => {
                this.hideTyping();
                console.log('Chatbot response:', response); // Debug log
                
                if (response && response.success && response.response) {
                    this.addMessage(response.response, 'bot', response.query_id);
                } else if (response && response.response) {
                    this.addMessage(response.response, 'bot', response.query_id);
                } else if (response && response.success === false && response.response) {
                    // Handle error response from server
                    this.addMessage(response.response, 'bot', response.query_id);
                } else {
                    console.error('Unexpected response:', response);
                    // Show more detailed error if available
                    const errorMsg = response && response.error ? response.error : 
                                   response && response.message ? response.message :
                                   'Sorry, I encountered an error. Please try again.';
                    this.addMessage(errorMsg, 'bot');
                }
            },
            error: (xhr, status, error) => {
                this.hideTyping();
                console.error('AJAX Error:', status, error);
                console.error('Response:', xhr.responseText);
                console.error('Status Code:', xhr.status);
                console.error('Request URL:', requestUrl);
                console.error('Full Error Details:', {
                    status: xhr.status,
                    statusText: xhr.statusText,
                    responseText: xhr.responseText,
                    readyState: xhr.readyState
                });
                
                let errorMsg = 'Sorry, I couldn\'t process your request. Please try again.';
                
                // Try to parse error response
                if (xhr.responseText) {
                    try {
                        const errorData = JSON.parse(xhr.responseText);
                        // Prioritize response field, then message, then error
                        if (errorData.response) {
                            errorMsg = errorData.response;
                        } else if (errorData.message) {
                            errorMsg = errorData.message;
                        } else if (errorData.error) {
                            errorMsg = errorData.error;
                        } else if (errorData.error_type) {
                            errorMsg = 'Error: ' + (errorData.response || errorData.error || 'Unknown error');
                        }
                    } catch (e) {
                        // Not JSON, check if it's HTML error page
                        if (xhr.status === 500) {
                            // Try to extract error message from HTML if possible
                            const htmlMatch = xhr.responseText.match(/Fatal error: ([^<]+)/i);
                            if (htmlMatch) {
                                errorMsg = 'Server error: ' + htmlMatch[1].substring(0, 100);
                            } else if (xhr.responseText.trim() === '') {
                                errorMsg = 'Server error (500): Empty response. Check PHP error logs. URL: ' + requestUrl;
                            } else {
                                errorMsg = 'Server error (500). Response: ' + xhr.responseText.substring(0, 200);
                            }
                        } else if (xhr.status === 404) {
                            errorMsg = 'Chatbot endpoint not found (404). URL: ' + requestUrl;
                        } else if (xhr.status === 403) {
                            errorMsg = 'Access denied (403). Please check your permissions.';
                        } else if (xhr.status === 0) {
                            errorMsg = 'Network error. Check if server is running and URL is correct: ' + requestUrl;
                        } else {
                            errorMsg = 'Error ' + xhr.status + ': ' + (xhr.responseText.substring(0, 200) || xhr.statusText);
                        }
                    }
                } else {
                    if (xhr.status === 0) {
                        errorMsg = 'Network error. Unable to connect to server. URL: ' + requestUrl;
                    } else if (xhr.status === 500) {
                        errorMsg = 'Server error (500): Empty response. Check PHP error logs at: C:\\xampp\\php\\logs\\php_error_log or writable/logs/';
                    }
                }
                
                this.addMessage(errorMsg, 'bot');
            }
        });
    },

    addMessage: function(message, type, queryId = null) {
        if (!this.messagesContainer) return;

        const messageDiv = document.createElement('div');
        messageDiv.className = 'voice-message ' + type + '-message';
        if (queryId) {
            messageDiv.setAttribute('data-query-id', queryId);
        }
        
        const messageStyle = type === 'user' 
            ? 'background: #667eea; color: white; margin-left: 20%; padding: 12px; border-radius: 10px; margin-bottom: 12px;'
            : 'background: #e9ecef; padding: 12px; border-radius: 10px; margin-bottom: 12px;';
        
        messageDiv.style.cssText = messageStyle;
        
        const messageP = document.createElement('p');
        messageP.style.cssText = 'margin: 0; font-size: 14px; white-space: pre-wrap; line-height: 1.5;';
        
        // Parse message and make URLs clickable
        if (type === 'bot' && message) {
            // Split by double newlines first to handle numbered lists with URLs
            const sections = message.split('\n\n');
            const formattedSections = sections.map(section => {
                const lines = section.split('\n');
                const formattedLines = lines.map((line, index) => {
                    // Check if line is a numbered list item (starts with number and dot)
                    if (line.match(/^\d+\.\s/)) {
                        // Extract number and text
                        const match = line.match(/^(\d+\.)\s(.+)/);
                        if (match) {
                            const number = match[1];
                            const text = match[2];
                            // Check if next line is a URL
                            if (index + 1 < lines.length && lines[index + 1].match(/^(https?:\/\/|\/index\.php|index\.php)/)) {
                                const url = lines[index + 1].trim();
                                const fullUrl = url.startsWith('http') ? url : (window.location.origin + (url.startsWith('/') ? url : '/' + url));
                                // Return numbered item with clickable link
                                return `${number} <a href="${fullUrl}" target="_blank" style="color: #667eea; text-decoration: underline; cursor: pointer; font-weight: 500;">${text}</a>`;
                            }
                            return line; // No URL found, return as is
                        }
                    }
                    
                    // Check if line is a URL (starts with http:// or https:// or /index.php or index.php)
                    if (line.match(/^(https?:\/\/|\/index\.php|index\.php)/)) {
                        // Skip URL lines that are already processed with numbered items
                        return '';
                    }
                    
                    // Check if line contains a URL in the middle
                    const urlMatch = line.match(/(https?:\/\/[^\s]+|\/index\.php[^\s]*|index\.php[^\s]*)/);
                    if (urlMatch) {
                        const url = urlMatch[1];
                        const fullUrl = url.startsWith('http') ? url : (window.location.origin + (url.startsWith('/') ? url : '/' + url));
                        const linkText = line.replace(url, '').trim() || url;
                        return line.replace(url, `<a href="${fullUrl}" target="_blank" style="color: #667eea; text-decoration: underline; cursor: pointer;">${linkText || url}</a>`);
                    }
                    
                    return line;
                });
                
                // Filter out empty lines and join
                return formattedLines.filter(line => line !== '').join('<br>');
            });
            
            // Join sections with double line breaks
            messageP.innerHTML = formattedSections.join('<br><br>');
        } else {
            messageP.textContent = message;
        }
        
        messageDiv.appendChild(messageP);
        
        // Add feedback buttons for bot messages
        if (type === 'bot' && queryId) {
            this.addFeedbackButtons(messageDiv, queryId);
        }
        
        this.messagesContainer.appendChild(messageDiv);
        
        // Scroll to bottom
        this.messagesContainer.scrollTop = this.messagesContainer.scrollHeight;
    },
    
    addFeedbackButtons: function(messageDiv, queryId) {
        const feedbackDiv = document.createElement('div');
        feedbackDiv.className = 'feedback-buttons';
        feedbackDiv.style.cssText = 'margin-top: 8px; display: flex; gap: 8px; align-items: center;';
        
        const thumbsUp = document.createElement('button');
        thumbsUp.innerHTML = '👍';
        thumbsUp.title = 'Helpful';
        thumbsUp.className = 'feedback-btn feedback-btn-up';
        thumbsUp.setAttribute('data-query-id', queryId);
        thumbsUp.onclick = () => {
            if (!thumbsUp.disabled) {
                this.handleFeedbackClick(thumbsUp, queryId, 1, true);
            }
        };
        
        const thumbsDown = document.createElement('button');
        thumbsDown.innerHTML = '👎';
        thumbsDown.title = 'Not helpful';
        thumbsDown.className = 'feedback-btn feedback-btn-down';
        thumbsDown.setAttribute('data-query-id', queryId);
        thumbsDown.onclick = () => {
            if (!thumbsDown.disabled) {
                this.handleFeedbackClick(thumbsDown, queryId, 0, false);
            }
        };
        
        feedbackDiv.appendChild(thumbsUp);
        feedbackDiv.appendChild(thumbsDown);
        messageDiv.appendChild(feedbackDiv);
    },
    
    handleFeedbackClick: function(button, queryId, rating, wasHelpful) {
        // Disable both buttons to prevent double-click
        const feedbackDiv = button.parentElement;
        const allButtons = feedbackDiv.querySelectorAll('.feedback-btn');
        allButtons.forEach(btn => {
            btn.disabled = true;
        });
        
        // Visual feedback - animate click
        button.style.transform = 'scale(0.9)';
        setTimeout(() => {
            button.style.transform = 'scale(1.1)';
            // Add selected class for styling
            button.classList.add('selected');
        }, 100);
        
        // Show confirmation message
        const existingConfirmation = feedbackDiv.querySelector('.feedback-confirmation');
        if (existingConfirmation) {
            existingConfirmation.remove();
        }
        
        const confirmation = document.createElement('span');
        confirmation.className = 'feedback-confirmation';
        confirmation.textContent = wasHelpful ? '✓ Thank you!' : '✓ Noted';
        feedbackDiv.appendChild(confirmation);
        
        // Submit feedback
        this.submitFeedback(queryId, rating, wasHelpful);
        
        // Remove confirmation after 2 seconds
        setTimeout(() => {
            if (confirmation.parentElement) {
                confirmation.style.animation = 'fadeOut 0.3s ease';
                setTimeout(() => {
                    confirmation.remove();
                }, 300);
            }
        }, 2000);
    },
    
    submitFeedback: function(queryId, rating, wasHelpful) {
        let requestUrl;
        if (typeof get_uri !== 'undefined') {
            requestUrl = get_uri('chatbot/submit_feedback');
        } else if (typeof AppHelper !== 'undefined' && AppHelper.baseUrl) {
            let baseUrl = AppHelper.baseUrl;
            if (!baseUrl.endsWith('/')) baseUrl += '/';
            if (baseUrl.indexOf('index.php') === -1) {
                requestUrl = baseUrl + 'index.php/chatbot/submit_feedback';
            } else {
                requestUrl = baseUrl + 'chatbot/submit_feedback';
            }
        } else {
            requestUrl = window.location.origin + '/index.php/chatbot/submit_feedback';
        }
        
        $.ajax({
            url: requestUrl,
            type: 'POST',
            data: {
                query_id: queryId,
                rating: rating,
                was_helpful: wasHelpful ? 1 : 0
            },
            dataType: 'json',
            success: (response) => {
                if (response && response.success) {
                    console.log('Feedback submitted successfully');
                }
            },
            error: (xhr) => {
                console.error('Feedback submission error:', xhr);
            }
        });
    },

    showTyping: function() {
        if (!this.messagesContainer) return;

        const typingDiv = document.createElement('div');
        typingDiv.id = 'voice-typing';
        typingDiv.className = 'voice-message bot-message';
        typingDiv.style.cssText = 'background: #e9ecef; padding: 12px; border-radius: 10px; margin-bottom: 12px;';
        typingDiv.innerHTML = '<p style="margin: 0; font-size: 14px; color: #666;">Typing...</p>';
        
        this.messagesContainer.appendChild(typingDiv);
        this.messagesContainer.scrollTop = this.messagesContainer.scrollHeight;
    },

    hideTyping: function() {
        const typingDiv = document.getElementById('voice-typing');
        if (typingDiv) {
            typingDiv.remove();
        }
    }
};

