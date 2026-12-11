# openfactux Backend

A Laravel-based backend application for electronic invoice (DTE - Documento Tributario Electrónico) processing and management, designed for El Salvador's tax system integration.

## 🚀 Overview

openfactux Backend is a comprehensive API service built with Laravel 12 that handles electronic invoice processing, user authentication, and integration with El Salvador's Ministry of Finance (Hacienda) systems. The application uses MongoDB for flexible document storage and provides RESTful APIs for frontend applications.

## ✨ Key Features

### 📄 DTE (Electronic Tax Document) Management
- **DTE Document Processing**: Handle various types of electronic tax documents
- **Document Structure Management**: Organized models for DTE components:
  - `DteDocument`: Main document entity
  - `DteCuerpoDocumento`: Document body/content
  - `DteEmisor`: Document issuer information
  - `DteReceptor`: Document recipient information
  - `DteIdentificacion`: Document identification data
  - `DteResumen`: Document summary with financial calculations
  - `DteDocumentStructured`: Structured document format

### 🏛️ Hacienda Integration
- **Ministry of Finance API Integration**: Connect with El Salvador's tax authority systems
- **Authentication Service**: Secure login to government systems
- **Document Signing**: Digital signature capabilities for tax documents
- **Multiple Document Types**: Support for different DTE formats (Factura, CF, etc.)

### 🔐 Authentication & Security
- **Laravel Sanctum**: Token-based API authentication
- **User Management**: Registration, login, logout, and token refresh
- **Secure API Endpoints**: Protected routes with middleware

### 📚 Content Management
- **Blog System**: Full CRUD operations for blog posts
- **External API Integration**: Fetch content from external sources (JSONPlaceholder)
- **Movie Database**: MongoDB-based movie collection with IMDB integration

### 🗄️ Database Architecture
- **MongoDB Integration**: Primary database using Laravel MongoDB package
- **Multi-Database Support**: Configured for SQLite, MySQL, MariaDB, PostgreSQL
- **Flexible Schema**: Document-based storage for complex DTE structures

## 🛠️ Technology Stack

- **Framework**: Laravel 12.x
- **PHP Version**: 8.2+
- **Database**: MongoDB (Primary), SQLite (Default)
- **Authentication**: Laravel Sanctum
- **Testing**: Pest PHP
- **Package Management**: Composer
- **Development Tools**: Laravel Pail, Pint, Sail

## 📁 Project Structure

```
app/
├── Http/Controllers/
│   ├── Api/
│   │   ├── AuthController.php      # API authentication
│   │   └── ConfigController.php    # Configuration endpoints
│   ├── BlogController.php          # Blog management
│   ├── HaciendaController.php      # Tax authority integration
│   └── MovieController.php         # Movie database operations
├── Models/
│   ├── Blog.php                    # Blog post model
│   ├── Movie.php                   # Movie model
│   ├── User.php                    # User authentication
│   └── Dte*.php                    # DTE document models
└── Services/
    └── MHService.php               # Ministry of Finance service
```

## 🔌 API Endpoints

### Authentication
- `POST /api/login` - User authentication
- `POST /api/register` - User registration
- `POST /api/logout` - User logout
- `GET /api/refresh` - Token refresh

### DTE & Hacienda
- `POST /api/login-mh` - Ministry of Finance authentication
- `POST /api/sign-dte` - Sign electronic documents
- `POST /api/send-dte-mh` - Send signed DTE to Hacienda
- `POST /api/automatic-dte` - Complete automated DTE workflow
- `GET /api/generate-code` - Generate codigo de generacion

### Credit Fiscal (DTE Type 03)
- `POST /api/credit-fiscal/process` - Automated Credit Fiscal workflow
- `POST /api/credit-fiscal/get-signed` - Get signed DTE details by codigo de generacion
- `POST /api/credit-fiscal/validate` - Validate existing Credit Fiscal

### Nota de Crédito (DTE Type 05)
- `POST /api/nota-credito/process` - Automated Credit Note workflow to invalidate DTEs

### Blog Management
- `GET /api/blog` - List all blog posts
- `GET /api/blog/{id}` - Get specific blog post
- `GET /api/blog/posts` - Fetch external posts
- `GET /api/blog/fetch` - Import external content

### Movies
- `GET /api/movies` - List movies
- `POST /api/movies` - Create movie entry
- `GET /browse_movies/` - Browse filtered movies

### System
- `GET /api/health` - Health check endpoint

## ⚙️ Configuration

### Database Configuration
The application supports multiple database connections:
- **MongoDB**: Primary database for document storage
- **SQLite**: Default fallback database
- **MySQL/MariaDB**: Relational database option
- **PostgreSQL**: Enterprise database option

### Environment Variables
Key environment variables to configure:
```env
DB_CONNECTION=mongodb
MONGODB_URI=mongodb://localhost:27017
MONGODB_DATABASE=facturapp
```

## 🚀 Getting Started

### Prerequisites
- PHP 8.2 or higher
- Composer
- MongoDB
- Laravel requirements

### Installation
1. Clone the repository
2. Install dependencies: `composer install`
3. Copy environment file: `cp .env.example .env`
4. Generate application key: `php artisan key:generate`
5. Configure database settings in `.env`
6. Run migrations: `php artisan migrate`

### Development
```bash
# Start development server
composer run dev

# Run tests
composer run test

# Code formatting
./vendor/bin/pint
```

## 📊 Database Models

### DTE Models
- **DteResumen**: Financial summary with tax calculations, discounts, and payment information
- **DteDocument**: Main document container
- **DteCuerpoDocumento**: Document content and line items
- **DteEmisor/DteReceptor**: Issuer and recipient information
- **DteIdentificacion**: Document identification and metadata

### Application Models
- **User**: Authentication and user management
- **Blog**: Content management system
- **Movie**: Entertainment database with IMDB integration

## 🔒 Security Features

- Token-based authentication with Laravel Sanctum
- Input validation and sanitization
- Secure password hashing
- API rate limiting
- CORS configuration

## 🧪 Testing

The application uses Pest PHP for testing with feature and unit test coverage:
- Feature tests for API endpoints
- Unit tests for business logic
- Database testing with factories and seeders

## 📝 License

This project is licensed under the MIT License.
